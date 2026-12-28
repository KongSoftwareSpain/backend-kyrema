<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\CampoController;
use App\Http\Controllers\SociedadController;
use Illuminate\Support\Facades\Schema; // Importar el facade para el esquema
use App\Models\Sociedad;
use App\Models\Compania;
use Carbon\Carbon;

class ExportController extends Controller
{

    public function getReportData(Request $request)
    {
        // Validar los parámetros
        $request->validate([
            'tipo_producto_id' => 'required|integer',
            'fecha_desde' => 'required|date',
            'fecha_hasta' => 'required|date',
            'sociedad_id' => 'nullable|integer',
            'incluir_caducados' => 'nullable|boolean',
        ]);
        $incluirCaducados = $request->boolean('incluir_caducados');

        // Obtener los parámetros
        $tipoProductoId = $request->input('tipo_producto_id');
        $fechaDesde = $request->input('fecha_desde');
        $fechaHasta = $request->input('fecha_hasta');
        // Si no llega sociedad_id o es null, usar la sociedad del usuario autenticado.
        // Si llega 0, interpretar como "todas las sociedades".
        $sociedadId = $request->input('sociedad_id') !== null ? $request->input('sociedad_id') : $request->user()->id_sociedad;

        // Restricción de visibilidad por sociedad (subárbol del usuario)
        $sociedades = $this->resolverFiltroSociedades($request, $sociedadId);

        // Obtener las letras de identificación del tipo de producto
        $tipoProducto = DB::table('tipo_producto')->where('id', $tipoProductoId)->first();

        if (!$tipoProducto) {
            return response()->json(['error' => 'Tipo de producto no encontrado'], 404);
        }

        // Verificar si la tabla y la columna 'subproducto' existen
        $tableName = $tipoProducto->letras_identificacion;
        $hasSubproductoColumn = Schema::hasColumn($tableName, 'subproducto');
        $hasAnuladoColumn = Schema::hasColumn($tableName, 'anulado');

        // Rango [desde, hasta+1) para no liarte con horas
        $desde = Carbon::parse($fechaDesde)->toDateString();          // 'YYYY-MM-DD'
        $hasta = Carbon::parse($fechaHasta)->addDay()->toDateString(); // día siguiente

        // Estilo de fecha según cómo guardes la columna NVARCHAR:
        // - ISO 8601 con 'T'  -> 126 (p.ej. 2025-09-25T09:57:26)
        // - 'YYYY-MM-DD hh:mm:ss' -> 120
        $style = 126; // ajusta a 120 si tu formato no lleva 'T'

        $query = DB::table($tableName . ' as pc')
            ->selectRaw(
                // Evita que NULL anule la concatenación: usa CONCAT/ISNULL
                "CONCAT(pc.nombre_socio,' ',pc.apellido_1,' ',ISNULL(pc.apellido_2,'')) as nombre_completo"
            )
            ->addSelect([
                'pc.dni',
                'pc.codigo_producto',
            ])
            // Si quieres devolver también las fechas ya convertidas:
            ->selectRaw("TRY_CONVERT(datetime2, pc.[fecha_de_emisión], {$style}) as fecha_de_emision")
            ->selectRaw("TRY_CONVERT(datetime2, pc.[fecha_de_inicio], {$style})  as fecha_de_inicio")
            // Sociedad asignada al seguro (igual que en la plataforma), no la del comercial vinculado al socio
            ->selectRaw("COALESCE(soc.nombre, pc.sociedad) as sociedad")
            ->addSelect([
                'pc.tipo_de_pago',
            ])
            ->leftJoin('sociedad as soc', 'pc.sociedad_id', '=', 'soc.id')
            ->leftJoin('comercial as c', 'pc.comercial_creador_id', '=', 'c.id')
            ->selectRaw("CASE WHEN pc.comercial_creador_id IS NOT NULL AND c.nombre IS NOT NULL THEN c.nombre ELSE 'No hay' END as referidos");

        // Producto = solo el nombre base. Las siglas (K1, K3, KVIP...) van aparte en subproducto_codigo.
        $query->selectRaw("? as producto", [$tipoProducto->nombre]);
        if ($hasSubproductoColumn) {
            $query->addSelect('pc.subproducto');
            $query->addSelect('pc.subproducto_codigo');
        }

        // Puestos (cacerías). Es un campo "select" con tramos ("Hasta 40", "De 21 a 40"...) y, según el
        // subproducto, se guarda en una columna distinta (Portugal usa numero_de_puestos; hay también
        // un legado nº_de_puestos). Se unifica igual que el listado de productos (normalizePuestos).
        // Solo se añade si la tabla tiene alguna de esas columnas, para no romper los demás productos.
        $columnasPuestos = array_values(array_filter(
            ['puestos', 'numero_de_puestos', 'nº_de_puestos'],
            fn($col) => Schema::hasColumn($tableName, $col)
        ));
        if (!empty($columnasPuestos)) {
            $candidatos = array_map(fn($col) => "NULLIF(LTRIM(RTRIM(pc.[{$col}])), '')", $columnasPuestos);
            $query->selectRaw("COALESCE(" . implode(', ', $candidatos) . ", 'Sin puestos') as puestos");
        }

        // Filtro de fechas con conversión explícita + rango semiclosed
        $query->whereRaw(
            "TRY_CONVERT(datetime2, pc.[fecha_de_emisión], {$style}) >= ? AND TRY_CONVERT(datetime2, pc.[fecha_de_emisión], {$style}) < ?",
            [$desde, $hasta]
        );

        // Filtrar por sociedad: $sociedades ya viene resuelto por resolverFiltroSociedades()
        // (mi sociedad + hijas para un no-admin, o el árbol elegido; vacío solo si el admin
        // no restringe, es decir "todo"). OJO: mirar $sociedadId aquí en vez de $sociedades
        // era el bug — empty(0) es true en PHP, así que con "Todas las sociedades" (id 0)
        // el filtro no se aplicaba nunca y cualquier usuario veía todas las sociedades.
        if (!empty($sociedades)) {
            $query->whereIn('pc.sociedad_id', $sociedades);
        }

        // Excluir los seguros anulados del informe
        if ($hasAnuladoColumn) {
            $query->where('pc.anulado', 0);
        }
        $this->filtrarEstado($query, $tableName, 'pc', $incluirCaducados);

        // Ejecutar la consulta
        $results = $query->get();

        // Obtener los ids de los tipos de producto (padre y subproductos si existen)
        $tipoProductoIds = collect([$tipoProductoId]);
        if ($hasSubproductoColumn) {
            $subIds = $results->pluck('subproducto')->filter()->unique();
            $tipoProductoIds = $tipoProductoIds->merge($subIds);
        }

        // Obtener las pólizas asociadas
        $polizasMap = DB::table('tipo_producto_polizas as tpp')
            ->join('polizas as p', 'tpp.poliza_id', '=', 'p.id')
            ->whereIn('tpp.tipo_producto_id', $tipoProductoIds)
            ->select('tpp.tipo_producto_id', 'p.numero')
            ->get()
            ->groupBy('tipo_producto_id')
            ->map(function ($group) {
                return $group->pluck('numero')->unique()->implode(' / ');
            });

        // Asignar pólizas y formatear fechas a cada fila
        $results->transform(function ($item) use ($polizasMap, $tipoProductoId) {
            $pid = property_exists($item, 'subproducto') && $item->subproducto !== null ? $item->subproducto : $tipoProductoId;
            $item->poliza = $polizasMap->get($pid) ?: 'N/A';

            if (!empty($item->fecha_de_emision)) {
                try {
                    $item->fecha_de_emision = Carbon::parse($item->fecha_de_emision)->format('Y-m-d H:i:s');
                } catch (\Exception $e) {
                    // Fallback
                }
            }

            if (!empty($item->fecha_de_inicio)) {
                try {
                    $item->fecha_de_inicio = Carbon::parse($item->fecha_de_inicio)->format('Y-m-d H:i:s');
                } catch (\Exception $e) {
                    // Fallback
                }
            }

            return $item;
        });

        if (!$hasSubproductoColumn) {
            $countsQuery = DB::table($tableName)
                ->whereRaw(
                    "TRY_CONVERT(datetime2, [fecha_de_emisión], {$style}) >= ? AND TRY_CONVERT(datetime2, [fecha_de_emisión], {$style}) < ?",
                    [$desde, $hasta]
                );

            if (!empty($sociedadId)) {
                $countsQuery->whereIn('sociedad_id', $sociedades);
            }

            if ($hasAnuladoColumn) {
                $countsQuery->where('anulado', 0);
            }
            $this->filtrarEstado($countsQuery, $tableName, null, $incluirCaducados);

            $counts = collect([
                [
                    'tipo_producto' => $tipoProducto->nombre,
                    'cantidad' => $countsQuery->count(),
                ]
            ]);
        } else {
            // Obtener la cantidad de productos por tipo diferenciando subproductos
            $countsQuery = DB::table($tableName)
                ->select(
                    DB::raw(
                        "CASE 
                                    WHEN subproducto IS NOT NULL THEN CONCAT('{$tipoProducto->nombre}', ' - ', subproducto_codigo) 
                                    ELSE '{$tipoProducto->nombre}' 
                            END as tipo_producto"
                    ),
                    DB::raw('COUNT(*) as cantidad')
                )
                ->whereRaw(
                    "TRY_CONVERT(datetime2, [fecha_de_emisión], {$style}) >= ? AND TRY_CONVERT(datetime2, [fecha_de_emisión], {$style}) < ?",
                    [$desde, $hasta]
                );

            if (!empty($sociedadId)) {
                $countsQuery->whereIn('sociedad_id', $sociedades);
            }

            if ($hasAnuladoColumn) {
                $countsQuery->where('anulado', 0);
            }
            $this->filtrarEstado($countsQuery, $tableName, null, $incluirCaducados);

            $counts = $countsQuery->groupBy(
                DB::raw("CASE 
                                    WHEN subproducto IS NOT NULL THEN CONCAT('{$tipoProducto->nombre}', ' - ', subproducto_codigo) 
                                    ELSE '{$tipoProducto->nombre}' 
                            END")
            )
                ->get();
        }

        return response()->json(['data' => $results, 'counts' => $counts]);
    }

    /**
     * Qué seguros entran en un informe además de quitar los anulados (petición de Canama, 28/12/2026):
     *  - nunca los que siguen pendientes de pago con tarjeta (pago cancelado o abandonado en el banco:
     *    no están contratados aunque la póliza exista unos minutos hasta que se borra);
     *  - por defecto solo los activos (sin caducar). Las cacerías (producto_c) entran siempre, porque
     *    caducan al día siguiente de la cacería;
     *  - con «Incluir caducados» entran también los caducados (los del historial).
     */
    private function filtrarEstado($query, string $tabla, ?string $alias, bool $incluirCaducados): void
    {
        $tabla = strtolower($tabla);
        $col = fn (string $c) => $alias ? "{$alias}.{$c}" : $c;

        if (Schema::hasColumn($tabla, 'pendiente_pago')) {
            $query->where(fn ($q) => $q->whereNull($col('pendiente_pago'))->orWhere($col('pendiente_pago'), 0));
        }

        if ($incluirCaducados || $tabla === 'producto_c' || !Schema::hasColumn($tabla, 'fecha_de_fin')) {
            return;
        }

        $ahora = Carbon::now()->format('Y-m-d\TH:i:s');
        $query->where(fn ($q) => $q->whereNull($col('fecha_de_fin'))->orWhere($col('fecha_de_fin'), '>=', $ahora));
    }

    /**
     * Resuelve el filtro de sociedades del informe según el usuario autenticado.
     * Las rutas autentican con Sanctum, así que el usuario sale del request.
     * - Admin de plataforma: se respeta la selección; vacío = sin filtro.
     * - Resto: "todas" (vacío) o una sociedad fuera de su alcance se sustituyen
     *   por su subárbol; una selección válida dentro de su alcance se respeta.
     * OJO: getArrayIdSociedadesHijas debe recibir el id como string.
     */
    private function resolverFiltroSociedades(Request $request, $sociedadId): array
    {
        $user = $request->user();
        $esAdmin = $user && $user->id_sociedad == env('SOCIEDAD_ADMIN_ID');

        if ($user && !$esAdmin) {
            $sociedadesPermitidas = SociedadController::getArrayIdSociedadesHijas((string) $user->id_sociedad);
            if (empty($sociedadId) || !in_array($sociedadId, $sociedadesPermitidas)) {
                $sociedadId = $user->id_sociedad;
            }
        }

        return !empty($sociedadId)
            ? SociedadController::getArrayIdSociedadesHijas((string) $sociedadId)
            : [];
    }

    /**
     * Informe de anexos: para cada tipo de anexo del producto devuelve sus
     * instancias emitidas en el rango (filtrado por fecha de emisión del ANEXO),
     * con los datos del socio/producto padre y los campos dinámicos del anexo.
     */
    public function getReportDataAnexos(Request $request)
    {
        $request->validate([
            'tipo_producto_id' => 'required|integer',
            'fecha_desde' => 'required|date',
            'fecha_hasta' => 'required|date',
            'sociedad_id' => 'nullable|integer',
            'incluir_caducados' => 'nullable|boolean',
        ]);
        $incluirCaducados = $request->boolean('incluir_caducados');

        $tipoProductoId = $request->input('tipo_producto_id');
        $sociedadId = $request->input('sociedad_id') !== null ? $request->input('sociedad_id') : $request->user()->id_sociedad;
        $sociedades = $this->resolverFiltroSociedades($request, $sociedadId);

        $tipoProducto = DB::table('tipo_producto')->where('id', $tipoProductoId)->first();
        if (!$tipoProducto) {
            return response()->json(['error' => 'Tipo de producto no encontrado'], 404);
        }

        // Si es un subproducto, los anexos y la tabla física cuelgan del padre
        $tipoPadre = $tipoProducto->padre_id
            ? DB::table('tipo_producto')->where('id', $tipoProducto->padre_id)->first()
            : $tipoProducto;

        $tablaProducto = strtolower($tipoPadre->letras_identificacion);
        if (!Schema::hasTable($tablaProducto)) {
            return response()->json(['error' => 'Tabla de producto no encontrada'], 404);
        }

        $tiposAnexo = DB::table('tipo_producto')
            ->where('tipo_producto_asociado', $tipoPadre->id)
            ->get();

        // Rango [desde, hasta+1) sobre la fecha de emisión del anexo
        $desde = Carbon::parse($request->input('fecha_desde'))->toDateString();
        $hasta = Carbon::parse($request->input('fecha_hasta'))->addDay()->toDateString();
        $style = 126;

        $productoTieneAnulado = Schema::hasColumn($tablaProducto, 'anulado');

        $informes = [];
        $counts = [];

        foreach ($tiposAnexo as $tipoAnexo) {
            $tablaAnexo = strtolower($tipoAnexo->letras_identificacion);
            if (!Schema::hasTable($tablaAnexo)) {
                continue;
            }

            $columnasAnexo = Schema::getColumnListing($tablaAnexo);
            $columnasProducto = Schema::getColumnListing($tablaProducto);

            // Campos dinámicos del anexo (solo los que existen como columna real)
            $camposDinamicos = DB::table('campos')
                ->where('tipo_producto_id', (string) $tipoAnexo->id)
                ->where('grupo', 'datos_anexo')
                ->get(['nombre', 'nombre_codigo'])
                ->filter(fn ($campo) => $campo->nombre_codigo && in_array($campo->nombre_codigo, $columnasAnexo))
                ->values();

            // Póliza(s) asociadas al tipo de anexo
            $polizaAnexo = DB::table('tipo_producto_polizas as tpp')
                ->join('polizas as pol', 'tpp.poliza_id', '=', 'pol.id')
                ->where('tpp.tipo_producto_id', $tipoAnexo->id)
                ->pluck('pol.numero')
                ->unique()
                ->implode(' / ');

            $query = DB::table($tablaAnexo . ' as a')
                ->join($tablaProducto . ' as p', 'a.producto_id', '=', 'p.id')
                ->leftJoin('sociedad as soc', 'p.sociedad_id', '=', 'soc.id')
                ->leftJoin('comercial as c', 'p.comercial_creador_id', '=', 'c.id')
                ->selectRaw("CONCAT(p.nombre_socio,' ',p.apellido_1,' ',ISNULL(p.apellido_2,'')) as nombre_completo")
                ->addSelect(['p.dni', 'p.codigo_producto'])
                ->selectRaw("COALESCE(soc.nombre, p.sociedad) as sociedad")
                ->selectRaw("CASE WHEN p.comercial_creador_id IS NOT NULL AND c.nombre IS NOT NULL THEN c.nombre ELSE 'No hay' END as referidos")
                // Emisión del ANEXO e inicio del producto vinculado
                ->selectRaw("TRY_CONVERT(datetime2, a.[fecha_de_emisión], {$style}) as fecha_de_emision")
                ->selectRaw("TRY_CONVERT(datetime2, p.[fecha_de_inicio], {$style}) as fecha_de_inicio");

            if (in_array('tipo_de_pago', $columnasProducto)) {
                $query->addSelect('p.tipo_de_pago');
            }

            foreach ($camposDinamicos as $campo) {
                $query->addSelect('a.' . $campo->nombre_codigo);
            }

            // Filtro por fecha de emisión del ANEXO
            $query->whereRaw(
                "TRY_CONVERT(datetime2, a.[fecha_de_emisión], {$style}) >= ? AND TRY_CONVERT(datetime2, a.[fecha_de_emisión], {$style}) < ?",
                [$desde, $hasta]
            );

            if (in_array('anulado', $columnasAnexo)) {
                $query->where('a.anulado', 0);
            }
            if ($productoTieneAnulado) {
                $query->where('p.anulado', 0);
            }
            $this->filtrarEstado($query, $tablaProducto, 'p', $incluirCaducados);
            if (in_array('pendiente_pago', $columnasAnexo)) {
                // Anexo añadido con tarjeta y no cobrado
                $query->where(fn ($q) => $q->whereNull('a.pendiente_pago')->orWhere('a.pendiente_pago', 0));
            }
            if (!empty($sociedades)) {
                $query->whereIn('p.sociedad_id', $sociedades);
            }

            // Fechas ya en formato español para el excel + póliza del tipo de anexo
            $data = $query->get()->map(function ($item) use ($polizaAnexo) {
                foreach (['fecha_de_emision', 'fecha_de_inicio'] as $campoFecha) {
                    if (!empty($item->$campoFecha)) {
                        try {
                            $item->$campoFecha = Carbon::parse($item->$campoFecha)->format('d/m/Y');
                        } catch (\Exception $e) {
                            // Se deja tal cual si no es parseable
                        }
                    }
                }
                $item->poliza = $polizaAnexo ?: 'N/A';
                return $item;
            });

            $informes[] = [
                'tipo_anexo' => [
                    'id' => $tipoAnexo->id,
                    'nombre' => $tipoAnexo->nombre,
                    'letras_identificacion' => $tipoAnexo->letras_identificacion,
                ],
                'columnas_anexo' => $camposDinamicos,
                'data' => $data,
            ];

            $counts[] = [
                'tipo_anexo' => $tipoAnexo->nombre,
                'cantidad' => $data->count(),
            ];
        }

        return response()->json(['informes' => $informes, 'counts' => $counts]);
    }



    public function exportToPdf($letrasIdentificacion, $id)
    {

        try {

            if (!$id) {
                return response()->json(['error' => 'ID no proporcionado'], 400);
            }

            // VALORES DEL PRODUCTO
            // Un subproducto (p. ej. PRODUCTO_TDOC1) no tiene tabla propia: vive
            // en la de su producto padre.
            $tabla = app(\App\Services\Payments\ProductoTableResolver::class)->tableName($letrasIdentificacion);

            if (!$tabla) {
                return response()->json(['error' => 'Tipo de producto no encontrado'], 400);
            }

            $valores = DB::table($tabla)->where('id', $id)->first();

            if (!$valores) {
                return response()->json(['error' => 'Valores no encontrados'], 400);
            }

            // Comprobar que $valores no tiene el campo 'subproducto'
            if (property_exists($valores, 'subproducto') && $valores->subproducto !== null) {
                $tipoProducto = DB::table('tipo_producto')->where('id', $valores->subproducto)->first();
            } else {
                // TIPO PRODUCTO
                $tipoProducto = DB::table('tipo_producto')->where('letras_identificacion', $letrasIdentificacion)->first();
            }

            if (!$tipoProducto) {
                return response()->json(['error' => 'Tipo de producto no encontrado'], 400);
            }

            $plantillasBase64 = [];

            // Plantilla vigente del tipo de producto (y de su padre, si es un
            // subproducto) en vez de la que quedó congelada en el producto al
            // crearse: así una sustitución de plantilla (aunque sea solo una
            // versión más ligera de la misma imagen) arregla también los
            // certificados ya emitidos, sin tener que regenerarlos uno a uno.
            // Si el tipo de producto tampoco tiene plantilla en esa página, se
            // recurre a la ruta congelada del propio producto como último
            // recurso.
            $tipoProductoPadre = $tipoProducto->padre_id
                ? DB::table('tipo_producto')->where('id', $tipoProducto->padre_id)->first()
                : null;

            $plantillaPaths = [];
            for ($i = 1; $i <= 8; $i++) {
                $col = 'plantilla_path_' . $i;
                $plantillaPaths[] = $tipoProducto->$col
                    ?? ($tipoProductoPadre->$col ?? null)
                    ?? ($valores->$col ?? null);
            }

            Log::info(print_r($plantillaPaths, true));

            foreach ($plantillaPaths as $path) {
                if ($path !== null) {
                    $fullPath = storage_path('app/public/' . $path);

                    if (!file_exists($fullPath)) {
                        $fullPath = public_path('storage/' . $path);
                    }

                    if (file_exists($fullPath)) {
                        $imageData = base64_encode(file_get_contents($fullPath));
                        $mimeType = mime_content_type($fullPath);
                        $plantillasBase64[] = "data:{$mimeType};base64,{$imageData}";
                    } else {
                        Log::error("Plantilla no encontrada. Intentado en: " . storage_path('app/public/' . $path) . " y " . public_path('storage/' . $path));
                        return response()->json(['error' => 'Plantilla no encontrada: ' . $path], 400);
                    }
                }
            }

            // Obtener los campos del tipo de producto con columna y fila no nulos
            $campos = CampoController::fetchCamposCertificado($tipoProducto->id);

            // LOGOS
            $camposLogos = CampoController::fetchCamposLogos($tipoProducto->id);

            foreach ($camposLogos as $campoLogo) {
                if ($campoLogo->tipo_logo == 'sociedad') {
                    if ($valores->sociedad_id == env('SOCIEDAD_ADMIN_ID')) {
                        $campoLogo->url = 'logos/logo_18.png';
                    } else {
                        // Logo vigente de la sociedad, no el que quedó congelado en el
                        // producto al crearse (logo_sociedad_path) — así un cambio de
                        // logo se refleja también en certificados ya emitidos, igual
                        // que se hace con las plantillas. Fallback a la ruta congelada
                        // si la sociedad no tiene (o ya no tiene) logo.
                        $sociedadLogo = Sociedad::find($valores->sociedad_id);
                        $campoLogo->url = ($sociedadLogo && $sociedadLogo->logo)
                            ? $sociedadLogo->logo
                            : $valores->logo_sociedad_path;
                    }
                } else {
                    $campoLogo->url = Compania::find($campoLogo->entidad_id)->logo;
                }

                // Buscar en public y en storage (en Azure el symlink public/storage
                // no siempre resuelve al mismo destino que storage/app/public).
                // is_file y no file_exists: con una sociedad sin logo la url llega vacía,
                // 'storage/' resuelve a la propia carpeta y file_exists la daba por buena
                // (file_get_contents sobre un directorio revienta con un 500).
                $logoPath = public_path('storage/' . $campoLogo->url);
                if (!is_file($logoPath)) {
                    $logoPath = storage_path('app/public/' . $campoLogo->url);
                }
                Log::info($logoPath);

                if (is_file($logoPath)) {

                    $logoData = base64_encode(file_get_contents($logoPath));
                    $logoMimeType = mime_content_type($logoPath);
                    $campoLogo->base64 = "data:{$logoMimeType};base64,{$logoData}";
                } else {
                    Log::warning('Logo no encontrado en ninguna ruta: ' . $campoLogo->url);
                    $campoLogo->base64 = '';
                }
            }

            // Obtener y colocar los datos de tipo_producto_polizas y las pólizas relacionadas
            $polizasTipoProducto = DB::table('tipo_producto_polizas')
                ->where('tipo_producto_id', $tipoProducto->id)
                ->get();

            $polizas = DB::table('polizas')
                ->whereIn('id', $polizasTipoProducto->pluck('poliza_id'))
                ->get();


            // Generar un objeto con tipo de producto, valores, campos y base64 de la plantilla
            $data = [
                'tipoProducto' => $tipoProducto,
                'valores' => $valores,
                'campos' => $campos,
                'polizas_tipo_producto' => $polizasTipoProducto,
                'polizas' => $polizas,
                'base64Plantillas' => $plantillasBase64,
                'logos' => $camposLogos
            ];

            return response()->json($data);
        } catch (\ErrorException $e) {

            return response()->json(['error' => $e->getMessage()], 500);
        } catch (\Exception $e) {
            Log::info($e);
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function exportAnexoExcelToPdf($tipoAnexoId, Request $request)
    {
        Log::info("DEBUG: exportAnexoExcelToPdf alcanzado. tipoAnexoId: $tipoAnexoId, id: " . $request->input('id'));

        // Obtener el id del request
        $id = $request->input('id');

        // Obtener el tipoAnexo desde las letrasIdentificacion (Para coger la plantilla)
        $tipoAnexo = DB::table('tipo_producto')
            ->where('id', $tipoAnexoId)
            ->first();


        $letrasIdentificacionAnexo = $tipoAnexo->letras_identificacion;

        // NECESITAMOS TAMBIEN LOS DATOS DEL PRODUCTO PARA RELLENAR LOS CAMPOS DE LA PLANTILLA
        $tipoProducto = DB::table('tipo_producto')
            ->where('id', $tipoAnexo->tipo_producto_asociado)
            ->first();

        $valores = DB::table($tipoProducto->letras_identificacion)->where('id', $id)->first();

        $plantillasBase64 = [];

        // Lista de posibles plantillas
        $plantillaPaths = [
            $tipoAnexo->plantilla_path_1,
            $tipoAnexo->plantilla_path_2,
            $tipoAnexo->plantilla_path_3,
            $tipoAnexo->plantilla_path_4,
            $tipoAnexo->plantilla_path_5,
            $tipoAnexo->plantilla_path_6,
            $tipoAnexo->plantilla_path_7,
            $tipoAnexo->plantilla_path_8,
        ];

        foreach ($plantillaPaths as $path) {
            if ($path !== null) {
                $fullPath = storage_path('app/public/' . $path);

                if (!file_exists($fullPath)) {
                    $fullPath = public_path('storage/' . $path);
                }

                if (file_exists($fullPath)) {
                    $imageData = base64_encode(file_get_contents($fullPath));
                    $mimeType = mime_content_type($fullPath);
                    $plantillasBase64[] = "data:{$mimeType};base64,{$imageData}";
                } else {
                    Log::error("Plantilla de anexo no encontrada. Intentado en: " . storage_path('app/public/' . $path) . " y " . public_path('storage/' . $path));
                    return response()->json(['error' => 'Plantilla no encontrada: ' . $path], 400);
                }
            }
        }


        // Coger los anexos relacionados con el id del producto de la tabla con el nombre $letrasIdentificacionAnexo.
        // Con anexo_id (opcional) se devuelve solo esa fila: es el PDF individual de un anexo.
        // Se mantiene el filtro por producto_id para no poder pedir un anexo de otro producto.
        $anexos = DB::table($letrasIdentificacionAnexo)
            ->where('producto_id', $id)
            ->when($request->filled('anexo_id'), fn($q) => $q->where('id', $request->input('anexo_id')))
            ->get();

        /* =======================================================================================================
           EXPLICACIÓN MUY GRANDE: FORZADO ESTRICTO DE FECHAS EN BACKEND (DESACTIVADO)
           =======================================================================================================
           Este bloque está comentado a petición. Su objetivo era solucionar de raíz el problema de que el PDF
           imprima la fecha del producto (ej: 01/06) en lugar de la del anexo (ej: 30/06).
           
           ¿Por qué pasa esto en la aplicación?
           1. Cuando se aprueba un producto, el PDF se genera y se guarda en Azure.
           2. Si se cambian las fechas del anexo sin volver a generar el PDF "Limpiamente" o si el cache de Azure
              sigue activo, el sistema descarga el PDF antiguo o utiliza las variables del producto padre que están
              en la variable $valores.
           
           ¿Qué hacía este código?
           Para que sea FÍSICAMENTE IMPOSIBLE que el frontend (con todos sus loops y validaciones) se equivoque
           e imprima la fecha del producto padre, este bloque tomaba las fechas de '$valores' (el producto)
           y las SOBREESCRIBÍA con fuerza bruta usando las fechas del '$anexoPrincipal'. 
           
           Al hacer esto en el Backend:
           - No importa si el generador de PDF confunde los sinónimos.
           - No importa si en la plantilla la variable se llama "fecha_de_emisión" o "inicio".
           - La única fecha que viajaría por internet hacia el frontend sería la fecha del anexo.
           
           Código original (Comentado):
           
           if ($anexos->count() > 0) {
               $anexoPrincipal = $anexos->first();
               
               // Reemplazar siempre por los valores del anexo
               $valores->fecha_de_inicio = $anexoPrincipal->fecha_de_inicio ?? null;
               
               // Cubrir emisiones con y sin tilde
               if(isset($anexoPrincipal->fecha_de_emisión)) {
                   $valores->fecha_de_emisión = $anexoPrincipal->fecha_de_emisión;
               }
               if(isset($anexoPrincipal->fecha_de_emision)) {
                   $valores->fecha_de_emision = $anexoPrincipal->fecha_de_emision;
               }
           } else {
               $valores->fecha_de_inicio = null;
               $valores->fecha_de_emisión = null;
               $valores->fecha_de_emision = null;
           }
        ======================================================================================================= */


        $campos = DB::table('campos')
            ->where('tipo_producto_id', $tipoAnexoId)
            ->whereNotNull('columna')
            ->whereNotNull('fila')
            ->whereNotIn('grupo', ['datos_anexo', 'datos_precio'])
            ->get();

        $camposAnexo = DB::table('campos')
            ->where('tipo_producto_id', $tipoAnexo->id)
            ->whereNotNull('columna')
            ->whereNotNull('fila')
            ->whereIn('grupo', ['datos_anexo', 'datos_precio'])
            ->get();


        // LOGOS
        $camposLogos = CampoController::fetchCamposLogos($tipoProducto->id);

        foreach ($camposLogos as $campoLogo) {
            if ($campoLogo->tipo_logo == 'sociedad') {
                if ($valores->sociedad_id == env('SOCIEDAD_ADMIN_ID')) {
                    $campoLogo->url = 'logos/logo_18.png';
                } else {
                    // Logo vigente de la sociedad, no el que quedó congelado en el
                    // producto al crearse (logo_sociedad_path) — ver exportToPdf.
                    $sociedadLogo = Sociedad::find($valores->sociedad_id);
                    $campoLogo->url = ($sociedadLogo && $sociedadLogo->logo)
                        ? $sociedadLogo->logo
                        : $valores->logo_sociedad_path;
                }
            } else {
                $campoLogo->url = Compania::find($campoLogo->entidad_id)->logo;
            }

            // Buscar en public y en storage (en Azure el symlink public/storage
            // no siempre resuelve al mismo destino que storage/app/public).
            // is_file y no file_exists: ver exportToPdf (url vacía = carpeta, no fichero).
            $logoPath = public_path('storage/' . $campoLogo->url);
            if (!is_file($logoPath)) {
                $logoPath = storage_path('app/public/' . $campoLogo->url);
            }
            Log::info($logoPath);

            if (is_file($logoPath)) {

                $logoData = base64_encode(file_get_contents($logoPath));
                $logoMimeType = mime_content_type($logoPath);
                $campoLogo->base64 = "data:{$logoMimeType};base64,{$logoData}";
            } else {
                Log::warning('Logo no encontrado en ninguna ruta: ' . $campoLogo->url);
                $campoLogo->base64 = '';
            }
        }

        $polizasTipoProducto = DB::table('tipo_producto_polizas')
            ->where('tipo_producto_id', $tipoAnexoId)
            ->get();

        $polizas = DB::table('polizas')
            ->whereIn('id', $polizasTipoProducto->pluck('poliza_id'))
            ->get();

        $data = [
            'tipoProducto' => $tipoAnexo,
            'valores' => $valores,
            'campos' => $campos,
            'anexos' => $anexos,
            'camposAnexo' => $camposAnexo,
            'polizas_tipo_producto' => $polizasTipoProducto,
            'polizas' => $polizas,
            'base64Plantillas' => $plantillasBase64,
            'logos' => $camposLogos
        ];

        return response()->json($data);
    }


    public function getPlantillaBase64(Request $request)
    {
        //Coger la ruta
        $path = $request->input('path');
        $file = Storage::disk('public')->get($path);
        $base64 = base64_encode($file);
        return response()->json(['base64' => $base64]);
    }

    public function getLogoBase64($tipoLogo, $entidad_id)
    {
        if ($entidad_id == null) {
            $entidad = Sociedad::find(env('SOCIEDAD_ADMIN_ID'));
        }

        if ($tipoLogo === env('TIPO_LOGO_SOCIEDAD', 'sociedad')) {
            $entidad = Sociedad::find($entidad_id);
        } else {
            $entidad = Compania::find($entidad_id);
        }

        Log::info($entidad);

        if (!$entidad) {
            return response()->json(['error' => 'Entidad no encontrada'], 404);
        }

        if (!$entidad->logo) {
            return null;
        }

        $path = public_path('storage/' . $entidad->logo);

        Log::info($path);

        if (!file_exists($path)) {
            return null;
        }

        $imageData = file_get_contents($path);
        $imageData = 'data:image/png;base64,' . base64_encode($imageData);

        Log::info($imageData);

        return response()->json($imageData);
    }
}
