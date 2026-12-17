<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;
use App\Models\TiposAnexos;
use App\Models\TipoProductoSociedad;
use App\Models\TipoProducto;
use App\Services\AnexoFechasService;
use App\Services\TarifasProgramadasService;
use Illuminate\Support\Facades\Config;

class AnexosController extends Controller
{
    public function getAnexosBloqueados($tipo_producto_asociado)
    {
        // 1. Obtener los subproductos asociados al tipo_producto_asociado
        $subproductos = DB::table('tipo_producto') // Asumiendo que tienes una tabla `subproductos`
            ->where('padre_id', $tipo_producto_asociado) // Reemplaza con tu campo adecuado
            ->pluck('id'); // Obtener solo los IDs de los subproductos

        // 2. Obtener los registros de `anexos_bloqueados_subproductos` que coinciden con esos subproductos
        $anexosBloqueados = DB::table('anexos_bloqueados_subproductos')
            ->whereIn('subproducto_id', $subproductos)
            ->get();

        return $anexosBloqueados->toArray(); // Retornar como array
    }


    public function saveAnexosBloqueados(Request $request)
    {
        // Validar el array de registros que llega en el request
        $request->validate([
            'anexos' => 'required|array',
            'anexos.*.subproducto_id' => 'required|integer|exists:tipo_producto,id',
            'anexos.*.anexo_id' => 'required|integer|exists:tipo_producto,id',
        ]);

        // Obtener el array de anexos
        $anexos = $request->input('anexos');

        // Extraer los IDs de los subproductos para eliminar registros existentes
        $subproductoIds = array_unique(array_column($anexos, 'subproducto_id'));

        // Eliminar todas las ocurrencias de los subproductos que llegan
        DB::table('anexos_bloqueados_subproductos')
            ->whereIn('subproducto_id', $subproductoIds)
            ->delete();

        // Insertar los nuevos registros
        foreach ($anexos as $anexo) {
            DB::table('anexos_bloqueados_subproductos')->insert([
                'subproducto_id' => $anexo['subproducto_id'],
                'anexo_id' => $anexo['anexo_id'],
                'created_at' => Carbon::now()->format('Y-m-d\TH:i:s'),
                'updated_at' => Carbon::now()->format('Y-m-d\TH:i:s'),
            ]);
        }

        return response()->json(['message' => 'Anexos bloqueados actualizados correctamente'], 200);
    }

    public function conectarAnexosConProducto($id_producto, Request $request){
        // Me llegará un array con todos los anexos que tengo que crear y conectar con el producto
        // Si ya tiene un id se cambia el mismo anexo sino se crea unno nuevo
        // El formato en el que llegan los anexos es el siguiente:
        // {id: '', formato: this.formatosAnexos[tipo_anexo.id], tipo_anexo: tipo_anexo}
        // La tabla en la que hay que meterlos es la siguiente:
        // SELECT TOP (1000) [id]
        //     ,[producto_id]
        //     ,[perro_asegurado]
        //     ,[created_at]
        //     ,[updated_at]
        // FROM [KYREMA].[dbo].[letras_identificacion que estan dentro del tipo_anexo]
        // Obtener el array de anexos desde el request
        $anexos = $request->input('anexos');

        // true mientras el producto está creado pero el pago con tarjeta aún no se ha
        // confirmado (ver RedsysInsiteController::notify()). El resto de flujos no lo mandan.
        $pendientePago = (bool) $request->input('pendiente_pago', false);

        // Cache de columnas por tabla: antes se pedía a BD en cada vuelta del foreach
        // (2 consultas por anexo). Con una rehala de 10 perros + 1 nuevo eso son ~20
        // consultas secuenciales contra un SQL Server que ya ha dado timeouts de login
        // en otras ocasiones; cuantas más consultas, más probable que una falle y tire
        // abajo toda la petición aunque los datos fueran correctos.
        $columnasPorTabla = [];

        try {
            // Regla de negocio: un anexo no puede empezar antes que su seguro padre y siempre
            // termina cuando termina el padre. Se calcula y valida TODO antes de escribir nada;
            // si incumple, DomainException -> 422 (ver catch más abajo).
            $fechasAnexos = is_array($anexos)
                ? app(AnexoFechasService::class)->calcularFechasAnexos($id_producto, $anexos)
                : [];

            // Todo o nada: si un perro falla a mitad de la lista, antes se quedaban
            // guardados los procesados hasta ese punto pero el usuario recibía un error
            // igualmente, lo que le hacía creer que no se había guardado nada y le obligaba
            // a borrar y repetir todo. Con la transacción, o se guardan todos o no se
            // guarda ninguno, y el mensaje de error refleja el estado real.
            DB::transaction(function () use ($anexos, $id_producto, $pendientePago, $fechasAnexos, &$columnasPorTabla) {
        $tiposConPrecioConservado = [];
        foreach ($anexos as $i => $anexo) {
            $tipoAnexo = $anexo['tipo_anexo']; // Tipo de anexo
            $letrasIdentificacion = strtolower($tipoAnexo['letras_identificacion']); // Nombre de la tabla
            $plantillasPaths = [
                $tipoAnexo['plantilla_path_1'], $tipoAnexo['plantilla_path_2'], $tipoAnexo['plantilla_path_3'], $tipoAnexo['plantilla_path_4'],
                $tipoAnexo['plantilla_path_5'], $tipoAnexo['plantilla_path_6'], $tipoAnexo['plantilla_path_7'], $tipoAnexo['plantilla_path_8'],
            ]; // Plantillas asociadas al anexo
            $anexoId = $anexo['id'] ?? null; // ID del anexo (si existe)
            $formato = $anexo['formato'] ?? []; // Campos dinámicos del anexo
            // Puede llegar sin tarifas si el frontend no tenía la tarifa cargada (p.ej. tipo de anexo desactivado)
            $tarifas = $anexo['tarifas'] ?? null;

            // Verificar que la tabla existe
            if (Schema::hasTable($letrasIdentificacion)) {
                // Construir los datos a insertar/actualizar, agregando siempre el id_producto y las marcas de tiempo

                $data = [
                    'producto_id' => $id_producto,
                    'blob_name' => '',
                    'pendiente_pago' => $pendientePago,
                    'updated_at' => Carbon::now()->format('Y-m-d\TH:i:s')
                ];

                // Precio programado: un anexo contratado antes del cambio conserva el suyo,
                // aunque el front lo reenvíe con la tarifa vigente
                if ($anexoId && is_array($tarifas)) {
                    $previo = DB::table($letrasIdentificacion)->where('id', $anexoId)->first();
                    $fecha = $previo->{'fecha_de_emisión'} ?? $previo->created_at ?? null;
                    if ($previo && app(TarifasProgramadasService::class)->contratadoAntesDeUnCambio($tipoAnexo['id'], $fecha)) {
                        $tarifas = null;
                        $tiposConPrecioConservado[] = $tipoAnexo['id'];
                    }
                }

                if (is_array($tarifas)) {
                    $data['precio_base'] = $tarifas['precio_base'] ?? 0;
                    $data['extra_1'] = $tarifas['extra_1'] ?? 0;
                    $data['extra_2'] = $tarifas['extra_2'] ?? 0;
                    $data['extra_3'] = $tarifas['extra_3'] ?? 0;
                    $data['precio_total'] = $tarifas['precio_total'] ?? 0;
                } elseif (!$anexoId) {
                    // Alta sin tarifas: precios a 0. En edición no se tocan los precios guardados.
                    $data['precio_base'] = 0;
                    $data['extra_1'] = 0;
                    $data['extra_2'] = 0;
                    $data['extra_3'] = 0;
                    $data['precio_total'] = 0;
                }

                // Agregar los campos dinámicos del formato
                foreach ($formato as $key => $value) {
                    // getAnexosPorProducto devuelve los datetime como "2026-10-19 18:37:54.000" y el
                    // front los reenvía igual. Con espacio, SQL Server (DATEFORMAT dmy) lo lee como
                    // año-día-mes y falla si el día es >12 ("valor fuera de intervalo"). Con "T" es
                    // independiente del idioma, que es el formato que usa el resto del código.
                    if (is_string($value) && preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})(\.\d+)?$/', $value, $m)) {
                        $value = $m[1] . 'T' . $m[2];
                    }
                    $data[$key] = $value;
                }
                // La marca la decide la petición, no un formato copiado de otro anexo (p. ej. al renovar)
                $data['pendiente_pago'] = $pendientePago;

                // blob_name no admite NULL: si el formato lo trae a null, no machacar el valor guardado
                if ($data['blob_name'] === null) {
                    if ($anexoId) {
                        unset($data['blob_name']);
                    } else {
                        $data['blob_name'] = '';
                    }
                }

                // Agregar la plantilla que tenga asignado el tipo de anexo
                $data['plantilla_path_1'] = $plantillasPaths[0];
                $data['plantilla_path_2'] = $plantillasPaths[1];
                $data['plantilla_path_3'] = $plantillasPaths[2];
                $data['plantilla_path_4'] = $plantillasPaths[3];
                $data['plantilla_path_5'] = $plantillasPaths[4];
                $data['plantilla_path_6'] = $plantillasPaths[5];
                $data['plantilla_path_7'] = $plantillasPaths[6];
                $data['plantilla_path_8'] = $plantillasPaths[7];

                // Fechas ya validadas contra el seguro padre: inicio, fin (= fin del padre) y duración.
                // Sustituyen a lo que haya mandado el front; en ediciones sin cambio de fechas no hay entrada.
                if (isset($fechasAnexos[$i])) {
                    $data = array_merge($data, $fechasAnexos[$i]);
                }

                if (!isset($columnasPorTabla[$letrasIdentificacion])) {
                    $columnasPorTabla[$letrasIdentificacion] = Schema::getColumnListing($letrasIdentificacion);
                }
                $columnasValidas = $columnasPorTabla[$letrasIdentificacion];

                if ($anexoId) {
                    // Si el anexo tiene un ID, se actualiza el registro existente. pendiente_pago no se
                    // toca: al pagar con tarjeta anexos nuevos de una póliza existente, el front reenvía
                    // también los anexos que ya tenía, y esos no dependen del pago (si este falla, se
                    // borran los que tengan pendiente_pago=1, ver CompraPendienteService).
                    unset($data['pendiente_pago']);
                    $datosFiltrados = array_intersect_key($data, array_flip($columnasValidas));
                    DB::table($letrasIdentificacion)->where('id', $anexoId)->update($datosFiltrados);
                } else {
                    // Si no tiene ID, se crea un nuevo registro
                    // Se añade el dato de created_at a data:
                    $data['created_at'] = Carbon::now()->format('Y-m-d\TH:i:s');
                    $data['fecha_de_emisión'] = Carbon::now()->format('Y-m-d\TH:i:s');

                    // fecha_de_inicio, fecha_de_fin y duracion vienen de AnexoFechasService
                    // (ya mezcladas en $data más arriba): el fin siempre es el del seguro padre,
                    // por lo que la duración del tipo de anexo ya no determina la fecha de fin.

                    $datosFiltrados = array_intersect_key($data, array_flip($columnasValidas));
                    DB::table($letrasIdentificacion)->insert($datosFiltrados);
                }
            } else {
                // Lanzar en vez de "return response()->json(...)": estamos dentro del
                // closure de DB::transaction, así que hay que abortarla con una excepción
                // para que revierta lo ya escrito en esta misma petición.
                throw new \RuntimeException("La tabla {$letrasIdentificacion} no existe.");
            }
        }

        if ($tiposConPrecioConservado) {
            $this->recalcularPrecioFinal($tiposConPrecioConservado[0], $id_producto);
        }
            });

            return response()->json(['message' => 'Anexos conectados con éxito'], 200);
        } catch (\DomainException $e) {
            // Fechas del anexo fuera del periodo del seguro padre: error de validación, no un fallo del servidor
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            // Devolver el mensaje real para poder diagnosticar desde el frontend
            Log::error('Error conectando anexos con producto', [
                'producto_id' => $id_producto,
                'error' => $e->getMessage(),
            ]);
            return response()->json(['error' => 'Error conectando anexos: ' . $e->getMessage()], 500);
        }
    }

    /** precio_final de la póliza = su precio + el de sus anexos activos, con lo que hay guardado. */
    private function recalcularPrecioFinal($idTipoAnexo, $id_producto): void
    {
        $idPadre = DB::table('tipo_producto')->where('id', $idTipoAnexo)->value('tipo_producto_asociado');
        $tablaPadre = strtolower((string) DB::table('tipo_producto')->where('id', $idPadre)->value('letras_identificacion'));
        if (!$tablaPadre || !Schema::hasColumn($tablaPadre, 'precio_final')) {
            return;
        }

        $total = (float) DB::table($tablaPadre)->where('id', $id_producto)->value('precio_total');
        foreach (DB::table('tipo_producto')->where('tipo_producto_asociado', $idPadre)->pluck('letras_identificacion') as $letras) {
            $tabla = strtolower($letras);
            if (!Schema::hasTable($tabla) || !Schema::hasColumn($tabla, 'producto_id')) {
                continue;
            }
            $anexos = DB::table($tabla)->where('producto_id', $id_producto);
            if (Schema::hasColumn($tabla, 'anulado')) {
                $anexos->where(fn ($q) => $q->whereNull('anulado')->orWhere('anulado', 0));
            }
            $total += (float) $anexos->sum('precio_total');
        }

        DB::table($tablaPadre)->where('id', $id_producto)->update(['precio_final' => $total]);
    }

    /**
     * Elimina una INSTANCIA de anexo (una fila de la tabla ANEXOS_*) de un producto.
     * No confundir con destroy(), que borra un TIPO de anexo.
     * Tras borrar, recalcula numero_anexos del producto padre.
     */
    public function eliminarAnexoInstancia($letrasIdentificacion, $id)
    {
        $nombreTabla = strtolower($letrasIdentificacion);

        if (!Schema::hasTable($nombreTabla)) {
            return response()->json(['error' => "La tabla {$nombreTabla} no existe."], 400);
        }

        $anexo = DB::table($nombreTabla)->where('id', $id)->first();
        if (!$anexo) {
            return response()->json(['error' => 'Anexo no encontrado.'], 404);
        }

        $idProducto = $anexo->producto_id ?? null;

        try {
            DB::transaction(function () use ($nombreTabla, $id, $idProducto, $letrasIdentificacion) {
                DB::table($nombreTabla)->where('id', $id)->delete();

                if (!$idProducto) {
                    return;
                }

                // El certificado no se regenera al imprimir: se descarga el PDF ya cacheado
                // en Azure (blob_name). Si no lo invalidamos aquí, se sigue imprimiendo el
                // documento antiguo, con el anexo borrado todavía dentro. Vaciarlo hace que
                // el front lo regenere desde BD en la siguiente descarga.
                // Se vacía a '' y no a null: la columna es NOT NULL en varias tablas.
                if (Schema::hasColumn($nombreTabla, 'blob_name')) {
                    DB::table($nombreTabla)->where('producto_id', $idProducto)->update(['blob_name' => '']);
                }

                // Recalcular numero_anexos del producto padre con los anexos activos restantes
                $tipoAnexo = DB::table('tipo_producto')->where('letras_identificacion', $letrasIdentificacion)->first();
                if (!$tipoAnexo || !$tipoAnexo->tipo_producto_asociado) {
                    return;
                }

                $padre = DB::table('tipo_producto')->where('id', $tipoAnexo->tipo_producto_asociado)->first();
                if (!$padre || !$padre->letras_identificacion) {
                    return;
                }

                $tablaPadre = strtolower($padre->letras_identificacion);
                if (!Schema::hasTable($tablaPadre)) {
                    return;
                }

                $tiposAnexo = DB::table('tipo_producto')
                    ->where('tipo_producto_asociado', $padre->id)
                    ->pluck('letras_identificacion');

                $total = 0;
                foreach ($tiposAnexo as $la) {
                    $tabla = strtolower($la);
                    // Sin producto_id no hay forma de relacionar la tabla con el producto
                    if (!Schema::hasTable($tabla) || !Schema::hasColumn($tabla, 'producto_id')) {
                        continue;
                    }

                    $query = DB::table($tabla)->where('producto_id', $idProducto);
                    // No todas las tablas ANEXOS_* tienen 'anulado' (las heredadas de
                    // migraciones antiguas no la tienen), igual que comprueba ExportController.
                    if (Schema::hasColumn($tabla, 'anulado')) {
                        $query->where('anulado', 0);
                    }
                    $total += $query->count();

                    // Los demás tipos de anexo del mismo producto comparten certificado,
                    // así que su PDF también queda obsoleto.
                    if ($tabla !== $nombreTabla && Schema::hasColumn($tabla, 'blob_name')) {
                        DB::table($tabla)->where('producto_id', $idProducto)->update(['blob_name' => '']);
                    }
                }

                $updatePadre = [];
                if (Schema::hasColumn($tablaPadre, 'numero_anexos')) {
                    $updatePadre['numero_anexos'] = $total;
                }
                // El certificado principal también lista los anexos: invalidarlo igual.
                if (Schema::hasColumn($tablaPadre, 'blob_name')) {
                    $updatePadre['blob_name'] = '';
                }
                if (!empty($updatePadre)) {
                    DB::table($tablaPadre)->where('id', $idProducto)->update($updatePadre);
                }
            });
        } catch (\Throwable $e) {
            Log::error('Error eliminando instancia de anexo', [
                'tabla' => $nombreTabla,
                'anexo_id' => $id,
                'producto_id' => $idProducto,
                'error' => $e->getMessage(),
            ]);
            return response()->json(['error' => 'Error eliminando el anexo: ' . $e->getMessage()], 500);
        }

        return response()->json(['message' => 'Anexo eliminado correctamente'], 200);
    }

    public function createTipoAnexo(Request $request){
         // Validar los datos recibidos
        $request->validate([
            'nombre' => 'required|string',
            'letras_identificacion' => 'required|string',
            'campos' => 'required|array',
            'campos.*.nombre' => 'required|string',
            'campos.*.tipo_dato' => 'required|string|in:text,number,date,decimal',
            'tipoProductoAsociado' => 'required|integer|exists:tipo_producto,id',
            'duracion' => 'nullable|array',
        ]);
        

        $nombre = $request->input('nombre');
        $letrasIdentificacion = $request->input('letras_identificacion');
        $campos = $request->input('campos');
        $tipoProductoAsociado = $request->input('tipoProductoAsociado');
        $duracion = $request->input('duracion')[0];

        // Gestión de la duración del tipo de producto
        $tipoDuracion = $duracion['tipo_dato'];
        $valorDuracion = null;

        // Array asociativo para relacionar tipos de duración con días
        $diasRelacionados = [
            'anual' => 365,   // Ejemplo: 365 días
            'mensual' => 30,  // Ejemplo: 30 días
            'diario' => 1,    // Ejemplo: 1 día
        ];

        if (array_key_exists($tipoDuracion, $diasRelacionados)) {
            // Asignar el valor de duración basado en el array asociativo
            $valorDuracion = $diasRelacionados[$tipoDuracion];
        } elseif ($tipoDuracion == 'dias_delimitados') {
            // Si el tipo de duración es 'dias_delimitados', coger la primera opción disponible
            $valorDuracion = $duracion['opciones'][0]['nombre'] ?? null;
        } elseif ($tipoDuracion == 'selector_dias') {
            // Add your code here for 'selector_dias' duration type
            $valorDuracion = Config::get('app.prefijo_duracion') . $letrasIdentificacion;
            $valorDuracion = strtolower($valorDuracion);
            Schema::create($valorDuracion, function (Blueprint $table) {
                $table->id();
                $table->string('duracion');
                $table->decimal('precio', 8, 2)->nullable();
                $table->timestamps();
            });
            if (!empty($duracion['opciones'])) {
                foreach ($duracion['opciones'] as $opcion) {
                    DB::table($valorDuracion)->insert([
                        'duracion' => $opcion['nombre'],
                        'precio' => $opcion['precio'] ?? null,
                        'created_at' => Carbon::now()->format('Y-m-d\TH:i:s'),
                        'updated_at' => Carbon::now()->format('Y-m-d\TH:i:s'),
                    ]);
                }
            }
        }

        // Definir el nombre de la nueva tabla usando las letras de identificación
        $nombreTabla = strtolower($letrasIdentificacion);

        // Crear la tabla en la base de datos
        Schema::create($nombreTabla, function (Blueprint $table) use ($campos) {
            $table->id();
            // Anexo guardado antes de cobrar con tarjeta (ver CompraPendienteService)
            $table->boolean('pendiente_pago')->default(false);

            // Agregar campos adicionales
            $table->unsignedBigInteger('producto_id')->nullable();
            $table->string('plantilla_path')->nullable();
            $table->string('duracion')->nullable();
            // Booleano de si está anulado o no
            $table->boolean('anulado')->default(false);

            foreach ($campos as $campo) {
                $nombreCampo = strtolower(str_replace(' ', '_', $campo['nombre']));
                switch ($campo['tipo_dato']) {
                    case 'text':
                        $table->string($nombreCampo)->nullable();
                        break;
                    case 'decimal':
                        $table->decimal($nombreCampo, 10, 2)->nullable();
                        break;
                    case 'number':
                        $table->integer($nombreCampo)->nullable();
                        break;
                    case 'date':
                        $table->date($nombreCampo)->nullable();
                        break;
                }
            }
            $table->timestamps();
        });

        // Insertar información del tipo de anexo en la tabla correspondiente y obtener el ID
        $tipoAnexoId = DB::table('tipos_anexos')->insertGetId([
            'nombre' => $nombre,
            'letras_identificacion' => $letrasIdentificacion,
            'id_tipo_producto' => $tipoProductoAsociado,
            'duracion' => $valorDuracion,
            'tipo_duracion' => $tipoDuracion,
            'created_at' => Carbon::now()->format('Y-m-d\TH:i:s'),
            'updated_at' => Carbon::now()->format('Y-m-d\TH:i:s'),
        ]);

        // Insertar información de los campos en la tabla 'campos_anexos'
        foreach ($campos as $campo) {
            DB::table('campos_anexos')->insert([
                'nombre' => $campo['nombre'],
                //nombre_codigo es el nombre pero todo en minusculas y reemplazando los espacios por guiones bajos
                'nombre_codigo' => strtolower(str_replace(' ', '_', $campo['nombre'])),
                'tipo_anexo' => $tipoAnexoId,
                'columna' => $campo['columna'] ?? null,
                'fila' => $campo['fila'] ?? null,
                'tipo_dato' => $campo['tipo_dato'],
                'obligatorio' => $campo['obligatorio'] ?? false,
                'created_at' => Carbon::now()->format('Y-m-d\TH:i:s'),
                'updated_at' => Carbon::now()->format('Y-m-d\TH:i:s'),
                'grupo' => $campo['grupo'] ?? null,
            ]);
        }

        self::insertDuracionEnCampos($duracion, $tipoAnexoId);

        return response()->json([
            'message' => 'Anexo creado con éxito',
            'id' => $tipoAnexoId,
            'letras_identificacion' => $letrasIdentificacion,
        ], 200);
    }

    private function insertDuracionEnCampos($duracion, $tipoProductoId){
        DB::table('campos_anexos')->insert([
            'nombre' => 'Duración',
            'nombre_codigo' => 'duracion',
            'tipo_anexo' => $tipoProductoId,
            'columna' => $duracion['columna'] ?? null,
            'fila' => $duracion['fila'] ?? null,
            'tipo_dato' => $duracion['tipo_dato'],
            'obligatorio' => $duracion['obligatorio'] ?? false,
            'created_at' => Carbon::now()->format('Y-m-d\TH:i:s'),
            'updated_at' => Carbon::now()->format('Y-m-d\TH:i:s'),
            'grupo' => $duracion['grupo'] ?? null,
        ]);
    }

    public function getAnexosPorProducto($id_tipo_producto , $id_producto){ 
        // IMPORTANTE PUEDE HABER MÁS DE UN TIPO ANEXO POR TIPO PRODUCTO
        // Necesito coger todos las letras_identificacion e ids de TiposAnexos que tengan id_tipo_producto = $id_tipo_producto

        // Las letras_identificacion usarlas como nombres de tablas y coger todos los anexos relacionados con el $id_producto y poner el anexo con el siguiente formato:
        // {id: '', formato: this.formatosAnexos[tipo_anexo.id], tipo_anexo: tipo_anexo} (Es decir que el tipo_anexo me lo deberia de haber guardado previamente)
        
        // Obtener los tipos de anexos asociados al tipo de producto
        $tiposAnexos = DB::table('tipo_producto')
        ->where('tipo_producto_asociado', $id_tipo_producto)
        ->get();

        // Si no hay anexos asociados al ID directo (ej: es un subproducto), buscamos por el padre
        if ($tiposAnexos->isEmpty()) {
            $subproducto = DB::table('tipo_producto')->where('id', $id_tipo_producto)->first();
            if ($subproducto && $subproducto->padre_id) {
                $tiposAnexos = DB::table('tipo_producto')
                    ->where('tipo_producto_asociado', $subproducto->padre_id)
                    ->get();
            }
        }

        $anexos = [];

        // Iterar sobre los tipos de anexos para buscar en las tablas correspondientes
        foreach ($tiposAnexos as $tipoAnexo) {
            $nombreTabla = strtolower($tipoAnexo->letras_identificacion);

            if (Schema::hasTable($nombreTabla)) {
                // Obtener los anexos de la tabla correspondiente al tipo de anexo
                $anexosDeTabla = DB::table($nombreTabla)
                    ->where('producto_id', $id_producto)
                    ->get();

                // Formatear cada anexo con el formato especificado
                foreach ($anexosDeTabla as $anexo) {
                    $anexos[] = [
                        'id' => $anexo->id,
                        // El formato son todos los campos excepto los campos de control (producto_id, created_at, updated_at)
                        // pendiente_pago va aparte para que no se copie al reenviar el formato (renovaciones)
                        'formato' => collect($anexo)->except(['id', 'producto_id', 'created_at', 'updated_at', 'pendiente_pago'])->toArray(),
                        'tarifas' => collect($anexo)->only(['precio_base', 'extra_1', 'extra_2', 'extra_3', 'precio_total'])->toArray(),
                        'tipo_anexo' => $tipoAnexo,
                        'pendiente_pago' => (bool) ($anexo->pendiente_pago ?? false),
                    ];
                }
            }
        }

        return response()->json($anexos);
    }

    public function show(string $id){
        $tipoAnexo = TiposAnexos::findOrFail($id);
        return response()->json($tipoAnexo);
    }


    public function getAnexosPorSociedad($id_sociedad){
        //Cogemos todos los tipos_productos asociados a esta sociedad:
        $tiposProductoSociedad = TipoProductoSociedad::where('id_sociedad', $id_sociedad)->get();

        $tiposProductoSociedadIds = $tiposProductoSociedad->pluck('id_tipo_producto');

        //Cogemos todos los tipos_anexo asociados a estos tipos_productos:
        $tiposAnexo = TipoProducto::whereIn('tipo_producto_asociado', $tiposProductoSociedadIds)->get();

        return response()->json($tiposAnexo);
    }

    public function getTipoAnexosPorTipoProducto($id_tipo_producto){

        $tiposAnexo = TipoProducto::activos()->where('tipo_producto_asociado', $id_tipo_producto)->get();

        return response()->json($tiposAnexo);

    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        
        $tipoAnexo = TipoProducto::findOrFail($id);
        $plantillasPaths = [$tipoAnexo->plantilla_path_1, $tipoAnexo->plantilla_path_2, $tipoAnexo->plantilla_path_3, $tipoAnexo->plantilla_path_4];

        // Borrar la tabla asociada al tipo de anexo
        $letrasIdentificacion = $tipoAnexo->letras_identificacion;
        $nombreTabla = strtolower($letrasIdentificacion);
        Schema::dropIfExists($nombreTabla);

        // Borrar el tipo de anexo de la base de datos
        $tipoAnexo->delete();

        // Borrar los campos asociados al tipo de anexo
        DB::table('campos')->where('tipo_producto_id', $id)->delete();

        //Eliminar las tarifas asociadas al tipo de anexo
        DB::table('tarifas_producto')->where('tipo_producto_id', $id)->delete();

        foreach ($plantillasPaths as $plantillaPath) {
            // Eliminar la plantilla si existe
            if ($plantillaPath && Storage::disk('public')->exists($plantillaPath)) {
                Storage::disk('public')->delete($plantillaPath);
            }
        }

        return response()->json(null, 204);
    }

    public function subirPlantillaAnexo($letrasIdentificacion, Request $request){

        if ($request->hasFile('plantilla')) {

            $archivoPlantilla = $request->file('plantilla');
            $nombreArchivo = $archivoPlantilla->getClientOriginalName();
            $rutaArchivo = 'plantillas/anexos/' . $nombreArchivo;

            // Comprobar si ya existe un archivo con el mismo nombre
            if (Storage::disk('public')->exists($rutaArchivo)) {
                return response()->json(['error' => 'Ya existe una plantilla con ese nombre'], 400);
            }

            // Guardar la plantilla Excel en el sistema de archivos
            $rutaPlantilla = Storage::disk('public')->putFileAs('plantillas/anexos', $archivoPlantilla, $nombreArchivo);

            // Añadir la ruta de la plantilla a la tabla tipo_producto
            DB::table('tipos_anexos')
                ->where('letras_identificacion', $letrasIdentificacion)
                ->update(['plantilla_path' => $rutaPlantilla]);

            return response()->json(['message' => 'Plantilla subida correctamente'], 200);
        } else {
            return response()->json(['error' => 'No se recibió ninguna plantilla'], 400);
        }

    }
}
