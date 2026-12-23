<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResuelveMapeosMigracion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tarjetas de emisora de la antigua -> producto_em (nueva, "Tarjeta emisoras - Acuerdo Kyrema").
 *
 * - tarjeta_emisora        -> subproducto 10289 "Emisoras Mesa Galega" (Mesa Galega y sus sociedades hijas)
 * - tarjeta_emisora_picos  -> subproducto 10290 "Emisoras Picos Europa" (Sdad. caza y pesca Picos de Europa)
 * - Entran las no borradas con valida_hasta >= corte (por defecto: vigentes y caducadas en los últimos 12 meses,
 *   la misma ventana que la lista principal de la nueva).
 * - La tarjeta antigua solo guarda nombre completo, DNI, marca, nº de serie y validez. El resto de datos
 *   personales sale del socio de la nueva con el mismo DNI (normalizado); si no lo hay, la tarjeta queda sin socio.
 * - Código: mesYaño de la emisión + EMG/EMP + numeración antigua (7 cifras). No choca con los nuevos, que usan
 *   el mes en curso y una secuencia que empieza en 1.
 * - fecha_de_fin = valida_hasta: es lo que de verdad caduca (las altas nuevas ponen 1 día en fecha_de_fin).
 * - Por defecto SIMULA (no escribe). Con --force inserta. Si el código ya existe, se salta (se puede relanzar).
 */
class MigrarTarjetasEmisora extends Command
{
    use ResuelveMapeosMigracion;

    protected $signature = 'migrate:tarjetas-emisora
                            {--force : Insertar de verdad (sin esto solo simula)}
                            {--corte= : valida_hasta mínima (Y-m-d). Por defecto hoy menos 12 meses}
                            {--detalle : Mostrar una línea por tarjeta (sin datos personales)}';

    protected $description = 'Migrar tarjeta_emisora y tarjeta_emisora_picos (antigua) a producto_em';

    private const ORIGENES = [
        'tarjeta_emisora' => ['id' => 'id_tarjeta_emisora', 'subproducto' => 10289, 'nombre' => 'Emisoras Mesa Galega', 'letras' => 'EMG'],
        'tarjeta_emisora_picos' => ['id' => 'id_tarjeta_emisora_picos', 'subproducto' => 10290, 'nombre' => 'Emisoras Picos Europa', 'letras' => 'EMP'],
    ];

    private const TIPO_PAGO_ID = 6;          // No completado (como el resto de lo migrado)
    private const TIPO_PAGO = 'No completado';

    private array $mapeoSociedades = [];
    private array $sociedades = [];
    private array $plantillas = [];

    public function handle(): int
    {
        $escribir = (bool) $this->option('force');
        $corte = $this->option('corte') ?: now()->subMonths(12)->format('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $corte)) {
            $this->error('--corte debe ser Y-m-d');
            return 1;
        }

        $destino = DB::connection('sqlsrv')->getDatabaseName();
        $this->info(($escribir ? 'MODO REAL: se insertará en ' : 'SIMULACION (no se escribe nada) contra ') . $destino . '.producto_em');
        $this->info("Tarjetas no borradas con valida_hasta >= {$corte}");

        // La antigua solo se lee: sesión de solo lectura comprobada antes de nada
        DB::connection('mysql')->statement('SET SESSION TRANSACTION READ ONLY');
        if ((int) DB::connection('mysql')->selectOne('select @@session.tx_read_only r')->r !== 1) {
            $this->error('No se pudo abrir la antigua en solo lectura');
            return 1;
        }

        $this->mapeoSociedades = $this->mapearSociedadesPorCodigoYNombre();
        $this->sociedades = DB::connection('sqlsrv')->table('sociedad')->get(['id', 'nombre', 'logo'])->keyBy('id')->all();
        foreach (self::ORIGENES as $o) {
            $tp = DB::connection('sqlsrv')->table('tipo_producto')->where('id', $o['subproducto'])->first();
            $this->plantillas[$o['subproducto']] = array_map(fn($i) => $tp->{'plantilla_path_' . $i} ?? null, range(1, 8));
        }

        // Códigos ya existentes y socios de la nueva por DNI normalizado (una sola consulta cada uno)
        $existentes = array_flip(DB::connection('sqlsrv')->table('producto_em')->pluck('codigo_producto')->all());
        $socios = [];
        foreach (DB::connection('sqlsrv')->table('socios')->orderBy('id')->get(['id', 'dni', 'nombre_socio', 'apellido_1', 'apellido_2', 'email', 'telefono', 'sexo', 'direccion', 'poblacion', 'provincia', 'codigo_postal', 'fecha_de_nacimiento']) as $s) {
            $k = $this->normalizarDni($s->dni);
            if ($k !== '' && !isset($socios[$k])) {
                $socios[$k] = $s; // el de menor id si hay duplicados
            }
        }

        $stats = ['total' => 0, 'vigentes' => 0, 'caducadas' => 0, 'migrados' => 0, 'saltados' => 0, 'errores' => 0, 'sin_socio' => 0, 'sin_sociedad' => 0, 'sin_comercial' => 0];
        $porSociedad = [];
        $hoy = now()->format('Y-m-d');

        foreach (self::ORIGENES as $tabla => $o) {
            $filas = DB::connection('mysql')->table($tabla)
                ->where('deleted', 0)
                ->where('valida_hasta', '>=', $corte . ' 00:00:00')
                ->orderBy($o['id'])
                ->get();
            $this->info("{$tabla}: {$filas->count()} tarjetas");

            $lote = [];
            foreach ($filas as $t) {
                $stats['total']++;
                try {
                    $datos = $this->transformar($t, $o, $socios, $stats, $hoy);
                    if (isset($existentes[$datos['codigo_producto']])) {
                        $stats['saltados']++;
                        continue;
                    }
                    $existentes[$datos['codigo_producto']] = true;
                    $datos['caducado'] ? $stats['caducadas']++ : $stats['vigentes']++;
                    $porSociedad[$datos['sociedad'] ?? '?'] = ($porSociedad[$datos['sociedad'] ?? '?'] ?? 0) + 1;

                    if ($this->option('detalle')) {
                        $this->line(sprintf(' %s | soc %s | comercial %s | socio %s | válida hasta %s%s',
                            $datos['codigo_producto'], $datos['sociedad_id'], $datos['comercial_id'], $datos['socio_id'] ?? 'SIN SOCIO',
                            substr($datos['valido_hasta_txt'], 0, 10), $datos['caducado'] ? ' (caducada)' : ''));
                    }
                    unset($datos['valido_hasta_txt']);
                    $lote[] = $datos;
                    $stats['migrados']++;
                } catch (\Throwable $e) {
                    $stats['errores']++;
                    $this->error("Error en {$tabla} #{$t->{$o['id']}}: " . mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 200));
                }
            }

            if ($escribir && $lote) {
                // Todo el origen en una transacción: o entra entero o no entra nada
                DB::connection('sqlsrv')->transaction(function () use ($lote) {
                    foreach (array_chunk($lote, 40) as $trozo) { // SQL Server: máx. 2100 parámetros por sentencia
                        DB::connection('sqlsrv')->table('producto_em')->insert($trozo);
                    }
                });
            } elseif ($lote) {
                // Simulación: sin tocar la base, comprueba que cada valor cabe en su columna
                $malas = $this->comprobarContraEsquema($lote);
                $stats['errores'] += count($malas);
                foreach (array_slice($malas, 0, 10) as $m) {
                    $this->error('  ' . $m);
                }
                if (!$malas) {
                    $this->info("  Comprobación contra el esquema de producto_em: correcta");
                }
            }
        }

        $this->table(['Concepto', 'Cantidad'], [
            ['Tarjetas en el filtro', $stats['total']],
            ['Migradas' . ($escribir ? '' : ' (simulado)'), $stats['migrados']],
            ['  vigentes', $stats['vigentes']], ['  caducadas (últimos meses)', $stats['caducadas']],
            ['Saltadas (ya existían)', $stats['saltados']], ['Errores', $stats['errores']],
            ['Sin socio en la nueva (quedan sin socio_id)', $stats['sin_socio']],
            ['Sin sociedad equivalente', $stats['sin_sociedad']], ['Sin comercial responsable', $stats['sin_comercial']],
        ]);
        $this->table(['Sociedad', 'Tarjetas'], collect($porSociedad)->map(fn($n, $s) => [$s, $n])->values()->all());

        return $stats['errores'] > 0 ? 1 : 0;
    }

    private function transformar($t, array $o, array $socios, array &$stats, string $hoy): array
    {
        $sociedadId = $this->mapeoSociedades[$t->id_sociedad] ?? null;
        if (!$sociedadId) {
            $stats['sin_sociedad']++;
            throw new \RuntimeException("sociedad antigua {$t->id_sociedad} sin equivalente");
        }
        $sociedad = $this->sociedades[$sociedadId] ?? null;

        $comercial = $this->comercialResponsableDeSociedad((int) $sociedadId);
        if (!$comercial) {
            $stats['sin_comercial']++;
            throw new \RuntimeException("sociedad {$sociedadId} sin comercial responsable");
        }

        $dniAntiguo = trim((string) $t->dni);
        $socio = $socios[$this->normalizarDni($dniAntiguo)] ?? null;
        if (!$socio) {
            $stats['sin_socio']++;
        }

        $emision = $this->fecha($t->created_at) ?? $this->fecha($t->valida_hasta);
        $valida = $this->fecha($t->valida_hasta);
        if (!$emision || !$valida) {
            throw new \RuntimeException('fechas inválidas');
        }
        $horaEmision = $t->created_at && strtotime((string) $t->created_at) ? date('H:i:s', strtotime((string) $t->created_at)) : '00:00:00';
        $duracion = (string) max(1, (new \DateTime($emision))->diff(new \DateTime($valida))->days);
        // CONVERT ..., 120: con el servidor en español 'aaaa-mm-dd' en datetime falla (día > 12) o cambia día por mes
        $dt = fn(string $f, string $h = '00:00:00') => DB::raw("CONVERT(datetime, '{$f} {$h}', 120)");
        $codigo = date('mY', strtotime($emision)) . $o['letras'] . str_pad((string) (int) $t->numeracion, 7, '0', STR_PAD_LEFT);
        $p = $this->plantillas[$o['subproducto']];
        $fnac = !empty($socio->fecha_de_nacimiento) && strtotime((string) $socio->fecha_de_nacimiento)
            ? date('Y-m-d', strtotime((string) $socio->fecha_de_nacimiento)) : null;

        return [
            'sociedad_id' => $sociedadId,
            'sociedad' => $sociedad->nombre ?? null,
            'tipo_de_pago_id' => self::TIPO_PAGO_ID,
            'tipo_de_pago' => self::TIPO_PAGO,
            'comercial_id' => $comercial['id'],
            'comercial_creador_id' => $comercial['id'],
            'comercial' => $comercial['nombre'] ?? 'Sistema',
            'mediante_pagina_web' => 0,
            'socio_id' => $socio->id ?? null,
            'pago_id' => null,
            'logo_sociedad_path' => $sociedad->logo ?? null,
            'plantilla_path_1' => $p[0], 'plantilla_path_2' => $p[1], 'plantilla_path_3' => $p[2], 'plantilla_path_4' => $p[3],
            'plantilla_path_5' => $p[4], 'plantilla_path_6' => $p[5], 'plantilla_path_7' => $p[6], 'plantilla_path_8' => $p[7],
            'duracion' => $duracion,
            'anulado' => 0,
            'caducado' => $valida < $hoy ? 1 : 0,
            'blob_name' => null,
            'codigo_producto' => $codigo,

            'precio_base' => 0, 'extra_1' => 0, 'extra_2' => 0, 'extra_3' => 0,
            'precio_total' => 0, 'precio_final' => '0',

            // Sin socio: la tarjeta solo tiene el nombre completo; va entero en nombre_socio
            'nombre_socio' => $socio->nombre_socio ?? mb_convert_case(trim((string) $t->nombre), MB_CASE_TITLE, 'UTF-8'),
            'apellido_1' => $socio ? $socio->apellido_1 : '',
            'apellido_2' => $socio ? $socio->apellido_2 : '',
            'dni' => $socio->dni ?? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $dniAntiguo)),
            'email' => $socio->email ?? null,
            'telefono' => $socio->telefono ?? null,
            'sexo' => $socio->sexo ?? null,
            'dirección' => $socio->direccion ?? null,
            'población' => $socio->poblacion ?? null,
            'provincia' => $socio->provincia ?? null,
            'codigo_postal' => $this->codigoPostalEntero($socio->codigo_postal ?? null),
            'fecha_de_nacimiento' => $fnac && (int) substr($fnac, 0, 4) >= 1753 ? $dt($fnac) : null,

            'marca' => trim((string) $t->marca) ?: null,
            'numero_serie' => trim((string) $t->n_serie) ?: null,
            'valido_hasta' => $dt($valida, '23:59:59'),
            'valido_hasta_txt' => $valida,
            'frecuencias' => null, // la antigua no las guarda

            'subproducto' => (string) $o['subproducto'],
            'subproducto_codigo' => $o['nombre'],
            'numero_anexos' => 0,

            'fecha_de_emisión' => $dt($emision, $horaEmision),
            'fecha_de_inicio' => $dt($emision, $horaEmision),
            'fecha_de_fin' => $dt($valida, '23:59:59'),
            'hora_de_emisión' => $horaEmision, 'hora_de_inicio' => $horaEmision, 'hora_de_fin' => '23:59:59',
            'created_at' => $dt($emision, $horaEmision),
            'updated_at' => DB::raw('GETDATE()'),
        ];
    }

    /** @return string[] problemas encontrados (columna inexistente, texto demasiado largo, NOT NULL vacío) */
    private function comprobarContraEsquema(array $lote): array
    {
        $cols = [];
        foreach (DB::connection('sqlsrv')->select("select c.name, t.name tipo, c.max_length, c.is_nullable, c.is_identity from sys.columns c join sys.types t on t.user_type_id = c.user_type_id where c.object_id = object_id('producto_em')") as $c) {
            $cols[$c->name] = $c;
        }
        $malas = [];
        foreach ($lote as $fila) {
            foreach ($fila as $col => $valor) {
                $c = $cols[$col] ?? null;
                if (!$c) { $malas[] = "{$fila['codigo_producto']}: columna inexistente {$col}"; continue; }
                if ($valor instanceof \Illuminate\Database\Query\Expression) { continue; }
                if ($valor === null && !$c->is_nullable) { $malas[] = "{$fila['codigo_producto']}: {$col} no admite vacío"; }
                if (is_string($valor) && $c->tipo === 'nvarchar' && $c->max_length > 0 && mb_strlen($valor) > $c->max_length / 2) {
                    $malas[] = "{$fila['codigo_producto']}: {$col} demasiado largo (" . mb_strlen($valor) . ')';
                }
            }
            foreach ($cols as $nombre => $c) {
                if (!$c->is_nullable && !$c->is_identity && !array_key_exists($nombre, $fila)) {
                    $malas[] = "{$fila['codigo_producto']}: falta {$nombre} (NOT NULL)";
                }
            }
        }

        return $malas;
    }

    private function normalizarDni(?string $dni): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $dni));
    }

    /** 'Y-m-d' o null si la fecha antigua es cero/inválida. */
    private function fecha($valor): ?string
    {
        if (!$valor || str_starts_with((string) $valor, '0000')) {
            return null;
        }
        $t = strtotime((string) $valor);

        return ($t && (int) date('Y', $t) >= 2000) ? date('Y-m-d', $t) : null;
    }
}
