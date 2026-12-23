<?php

namespace App\Http\Controllers;

use App\Models\Socio;
use App\Models\SocioComercial;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Comercial;
use App\Models\Sociedad;
use App\Models\TipoProducto;
use App\Models\SocioProducto;
use App\Services\Payments\ProductoTableResolver;
use App\Support\Dni;
use Illuminate\Support\Facades\Schema;
use App\Models\TipoProductoSociedad;
use App\Models\Categoria;
use Carbon\Carbon;
use Illuminate\Support\Facades\Password;
use App\Notifications\SetInitialPasswordNotification;

class SocioController extends Controller
{
    /**
     * El registro de socios es público y su sesión (Sanctum) entra en las mismas rutas que la de los
     * comerciales. Un socio solo puede ver y tocar SUS datos: con $id, solo el suyo; sin $id (listados,
     * búsquedas, altas de otros socios), nada. A los comerciales no les afecta.
     */
    private function soloElPropioSocio($id = null): void
    {
        $usuario = auth()->user(); // tras auth:sanctum, el guard por defecto es sanctum
        if ($usuario instanceof Socio && ($id === null || (int) $id !== (int) $usuario->id)) {
            abort(403, 'No tienes acceso a los datos de otros socios.');
        }
    }

    /** Como soloElPropioSocio, pero también deja pasar las fichas que el socio ha dado de alta. */
    private function soloElPropioOLosSuyos($id): void
    {
        $usuario = auth()->user();
        if (!$usuario instanceof Socio || (int) $id === (int) $usuario->id) {
            return;
        }
        $persona = Socio::find($id);
        if (!$persona || !$this->registradaPorMi($persona)) {
            $this->soloElPropioSocio($id);
        }
    }

    /** Un socio solo "tiene" las fichas que creó él, y mientras esa persona no tenga cuenta propia. */
    private function registradaPorMi(Socio $persona): bool
    {
        $usuario = auth()->user();

        return $usuario instanceof Socio
            && empty($persona->password)
            && DB::table('socios_registrados')
                ->where('id_socio', $usuario->id)
                ->where('id_socio_registrado', $persona->id)
                ->exists();
    }

    /** Socios con ese DNI, se escriba con o sin guiones, puntos, espacios o minúsculas. */
    private function porDni($dni)
    {
        $normalizado = Dni::normalize((string) $dni);

        return $normalizado === ''
            ? Socio::whereRaw('1 = 0')
            : Socio::whereRaw("UPPER(REPLACE(REPLACE(REPLACE(dni, ' ', ''), '-', ''), '.', '')) = ?", [$normalizado]);
    }

    public function index()
    {
        $this->soloElPropioSocio();
        $socios = Socio::all();
        return response()->json($socios);
    }

    /**
     * Búsqueda acotada por nombre/apellidos/DNI/email, para pickers del
     * frontend (Socio::all() en index() no vale para eso: no pagina ni filtra).
     */
    public function buscar(Request $request)
    {
        $this->soloElPropioSocio();
        $texto = trim((string) $request->query('q', ''));

        if ($texto === '') {
            return response()->json([]);
        }

        $socios = Socio::where('dni', 'like', "%{$texto}%")
            ->orWhere('nombre_socio', 'like', "%{$texto}%")
            ->orWhere('apellido_1', 'like', "%{$texto}%")
            ->orWhere('apellido_2', 'like', "%{$texto}%")
            ->orWhere('email', 'like', "%{$texto}%")
            ->orderBy('nombre_socio')
            ->limit(20)
            ->get(['id', 'dni', 'nombre_socio', 'apellido_1', 'apellido_2', 'email']);

        return response()->json($socios);
    }

    public function getAsegurado($dni, $categoria_id)
    {
        $candidatos = $this->porDni($dni)->where('categoria_id', $categoria_id)
            ->orderByRaw('CASE WHEN dni = ? THEN 0 ELSE 1 END', [$dni])->get();

        // Un socio solo "encuentra" su ficha y las que él ha dado de alta, no a otras personas por su DNI.
        // 404 y no 403, para no revelar si ese DNI existe.
        $usuario = auth()->user();
        if ($usuario instanceof Socio) {
            $candidatos = $candidatos->filter(
                fn ($s) => (int) $s->id === (int) $usuario->id || $this->registradaPorMi($s)
            );
        }

        $socio = $candidatos->first();

        return $socio
            ? response()->json($socio)
            : response()->json(['message' => 'Socio not found.'], 404);
    }

    /**
     * Pólizas de un socio en una tabla de producto. socios_productos está incompleto (en producción la
     * mayoría de las pólizas antiguas no tienen enlace), así que también cuentan las que llevan su socio_id
     * y, cuando mira un comercial, las que llevan su DNI. A un socio NO se le busca por DNI: un socio sin
     * DNI puede ponerse uno que no sea de otro socio (en Mis datos o al empezar una compra) y vería
     * pólizas ajenas.
     */
    private function polizasDelSocio(Socio $socio, string $tabla, $idsEnlazados, ?array $columnas = null): \Illuminate\Database\Query\Builder
    {
        $columnas ??= Schema::getColumnListing($tabla);
        $dni = auth()->user() instanceof Socio ? null : Dni::normalize($socio->dni);

        return DB::table($tabla)->where(function ($q) use ($socio, $columnas, $dni, $idsEnlazados) {
            $q->whereIn('id', collect($idsEnlazados)->all());
            if (in_array('socio_id', $columnas, true)) {
                $q->orWhere('socio_id', $socio->id);
            }
            if ($dni && in_array('dni', $columnas, true)) {
                $q->orWhereRaw("UPPER(REPLACE(REPLACE(REPLACE(dni, ' ', ''), '-', ''), '.', '')) = ?", [$dni]);
            }
        })->when(in_array('pendiente_pago', $columnas, true), function ($query) {
            // Sin pagar con tarjeta (cancelado o abandonado en el banco): no está contratada
            $query->where(fn ($q) => $q->whereNull('pendiente_pago')->orWhere('pendiente_pago', 0));
        });
    }

    /**
     * Pólizas del socio en todos los productos, para la ficha que se despliega al pulsar un socio en la
     * pestaña Socios del comercial (ver polizasDelSocio).
     */
    public function getPolizasBySocio($id, ProductoTableResolver $resolver)
    {
        $this->soloElPropioOLosSuyos($id);
        $socio = Socio::findOrFail($id);
        // De una persona que él registró, un socio solo ve las pólizas que contrató él para ella
        $comprador = $this->registradaPorMi($socio) ? auth()->user() : null;

        // Enlaces de socios_productos por tabla (sus letras pueden ser las de un subproducto)
        $enlazados = [];
        $enlaces = SocioProducto::where('id_socio', $id)->get(['id_producto', 'letras_identificacion']);
        foreach ($enlaces->groupBy('letras_identificacion') as $letras => $grupo) {
            if ($tabla = $resolver->tableName((string) $letras)) {
                $enlazados[$tabla] = array_merge($enlazados[$tabla] ?? [], $grupo->pluck('id_producto')->all());
            }
        }

        $polizas = [];
        // Productos (los tipos de anexo llevan tipo_producto_asociado y sus tablas no tienen socio ni DNI)
        $raices = TipoProducto::whereNull('padre_id')->whereNull('tipo_producto_asociado')
            ->whereNotNull('letras_identificacion')->get(['letras_identificacion', 'nombre']);
        $nombres = $raices->mapWithKeys(fn ($t) => [strtolower($t->letras_identificacion) => $t->nombre]);
        foreach ($nombres->keys()->merge(array_keys($enlazados))->unique() as $tabla) {
            $todas = Schema::getColumnListing($tabla); // vacía si la tabla no existe
            if (!$todas) {
                continue;
            }
            $columnas = array_values(array_intersect(
                ['id', 'codigo_producto', 'subproducto_codigo', 'fecha_de_inicio', 'fecha_de_fin', 'anulado'],
                $todas
            ));
            if ($comprador && (!in_array('socio_id', $todas, true) || !in_array('dni', $todas, true))) {
                continue;
            }
            $consulta = $comprador
                ? DB::table($tabla)->where('socio_id', $comprador->id)
                    ->whereRaw("UPPER(REPLACE(REPLACE(REPLACE(dni, ' ', ''), '-', ''), '.', '')) = ?", [Dni::normalize($socio->dni)])
                : $this->polizasDelSocio($socio, $tabla, $enlazados[$tabla] ?? [], $todas);
            foreach ($consulta->get($columnas) as $p) {
                $polizas[] = array_merge((array) $p, ['producto' => $nombres[$tabla] ?? $tabla, 'letras' => $tabla]);
            }
        }

        usort($polizas, fn ($a, $b) => strcmp((string) ($b['fecha_de_inicio'] ?? ''), (string) ($a['fecha_de_inicio'] ?? '')));

        return response()->json($polizas);
    }

    public function getSociosByComercial($id_comercial)
    {
        $this->soloElPropioSocio();
        // Solo las columnas que pinta la tabla de /socios (antes socios.*: en la sociedad admin
        // son todos los socios, y el DISTINCT sobre todas las columnas encarecía la consulta)
        $columnas = [
            'socios.id', 'socios.dni', 'socios.nombre_socio', 'socios.apellido_1', 'socios.apellido_2',
            'socios.telefono', 'socios.email', 'socios.vinculado', 'sociedad.nombre as nombre_sociedad',
        ];

        $query = Socio::join('socios_comerciales', 'socios.id', '=', 'socios_comerciales.id_socio')
            ->join('comercial', 'socios_comerciales.id_comercial', '=', 'comercial.id')
            ->join('sociedad', 'comercial.id_sociedad', '=', 'sociedad.id')
            ->select($columnas);

        $comercial = Comercial::find($id_comercial);

        if ($comercial && $comercial->responsable) {
            // Si es la sociedad admin, devolvemos TODOS los socios
            if ($comercial->id_sociedad == 1) { // Asumiendo ID 1 es admin, o usar constante si está disponible en este scope
                return $query->distinct()->get(); // distinct: no duplicar si un socio tiene múltiples comerciales
            }

            $sociedad = Sociedad::find($comercial->id_sociedad);
            $sociedades = array_map(fn ($s) => $s->id, $sociedad->getSociedadesHijasDesde($comercial->id_sociedad));
            $sociedades[] = $comercial->id_sociedad;

            return $query->whereIn('comercial.id_sociedad', $sociedades)->get();
        }

        return $query->where('socios_comerciales.id_comercial', $id_comercial)->get();
    }

    public function store(Request $request, $categoria_id)
    {
        // Un socio también da de alta: a las personas que asegura (quedan apuntadas en socios_registrados)
        $usuario = auth()->user();
        $esSocio = $usuario instanceof Socio;
        $data = $request->validate([
            'asegurado' => 'required|array',
            'sendEmail' => 'sometimes|boolean',

            'asegurado.id_comercial' => 'required|string',
            'asegurado.dni' => 'required|string',
            'asegurado.nombre_socio' => 'required|string',
            'asegurado.apellido_1' => 'nullable|string',
            'asegurado.apellido_2' => 'nullable|string',
            'asegurado.email' => 'nullable|email',
            'asegurado.telefono' => 'nullable|string',
            'asegurado.fecha_de_nacimiento' => 'required|date',
            'asegurado.sexo' => 'nullable|string',
            'asegurado.direccion' => 'nullable|string',
            'asegurado.poblacion' => 'nullable|string',
            'asegurado.provincia' => 'nullable|string',
            'asegurado.codigo_postal' => 'nullable|string',
            'asegurado.vinculado' => 'nullable|string|max:255',
        ], [
            'asegurado.email.email' => 'El formato del correo electrónico no es correcto.',
            'asegurado.categoria_id.required' => 'La categoría es obligatoria.',
            'asegurado.categoria_id.integer' => 'La categoría debe ser un número entero.',
            'asegurado.categoria_id.exists' => 'La categoría seleccionada no existe.',
        ]);

        $asegurado = $data['asegurado'];
        // A quien registra un socio no se le crea cuenta ni se le envía correo
        $sendEmail = !$esSocio && $request->boolean('sendEmail');

        if ($esSocio && !empty($usuario->dni) && Dni::equals($asegurado['dni'], $usuario->dni)) {
            return response()->json(['id' => $usuario->id]);
        }

        // Validar si el DNI ya existe globalmente
        $existentes = $this->porDni($asegurado['dni'])->get();

        if ($existentes->isNotEmpty()) {
            if (!$esSocio) {
                return response()->json(['message' => 'El DNI ya está en uso en esta categoría.'], 409);
            }
            // Puede asegurarla, pero sin ver ni cambiar lo que hay guardado: solo se le dice que ya existe
            $suya = $existentes->first(fn ($s) => $this->registradaPorMi($s));

            return response()->json($suya ? ['id' => $suya->id] : ['ya_existia' => true]);
        }

        $payload = [
            'categoria_id' => $categoria_id,
            'dni' => trim($asegurado['dni']),
            'nombre_socio' => $asegurado['nombre_socio'],
            'apellido_1' => $asegurado['apellido_1'] ?? null,
            'apellido_2' => $asegurado['apellido_2'] ?? null,
            'email' => $asegurado['email'] ?? null,
            'telefono' => $asegurado['telefono'] ?? null,
            'sexo' => $asegurado['sexo'] ?? null,
            'direccion' => $asegurado['direccion'] ?? null,
            'poblacion' => $asegurado['poblacion'] ?? null,
            'provincia' => $asegurado['provincia'] ?? null,
            'codigo_postal' => $asegurado['codigo_postal'] ?? null,
            'vinculado' => $asegurado['vinculado'] ?? null,
            'fecha_de_nacimiento' => Carbon::parse($asegurado['fecha_de_nacimiento'])->format('Y-m-d\TH:i:s'),
        ];

        if ($esSocio) {
            // Los registrados por la web llegan sin DNI: si el nombre es el suyo, se está guardando a sí mismo
            if (empty($usuario->dni) && $this->mismoNombre($usuario, $payload)) {
                foreach ($payload as $campo => $valor) {
                    if (empty($usuario->$campo) && !empty($valor)) {
                        $usuario->$campo = $valor;
                    }
                }
                $usuario->save();

                return response()->json(['id' => $usuario->id]);
            }
            // Se entra con el correo: dos fichas con el mismo dejarían a su titular sin poder entrar
            if (!empty($payload['email']) && Socio::where('email', $payload['email'])->exists()) {
                $payload['email'] = null;
            }
        }

        // Sin email no se puede enviar la notificación de contraseña
        $enviarBienvenida = $sendEmail && !empty($payload['email']);

        $socio = DB::transaction(function () use ($payload, $enviarBienvenida) {
            // 1. Crear socio con Eloquent
            $socio = Socio::create($payload);

            if (!$enviarBienvenida) {
                return $socio;
            }

            // 2. Generar token usando el sistema de Password Reset
            $token = Password::broker('socios')->createToken($socio);

            // 3. Guardar el token en la tabla password_resets
            DB::table('password_resets')->updateOrInsert(
                ['email' => $socio->email],
                [
                    'email' => $socio->email,
                    'token' => \Illuminate\Support\Facades\Hash::make($token),
                    'created_at' => now(),
                ]
            );

            // 4. Enviar notificación personalizada con el token generado
            $categoria = Categoria::find($payload['categoria_id']);
            $socio->notify(new SetInitialPasswordNotification(
                token: $token,
                email: $socio->email,
                categoryName: $categoria->nombre ?? 'Cánama Seguros',
                displayName: $socio->nombre_socio,
                productHint: 'Desde aquí podrás crear tu contraseña y ver tus productos contratados.'
            ));

            return $socio;
        });

        SocioComercial::create([
            'id_comercial' => $asegurado['id_comercial'],
            'id_socio' => $socio->id
        ]);

        if ($esSocio) {
            DB::table('socios_registrados')->insert([
                'id_socio' => $usuario->id,
                'id_socio_registrado' => $socio->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // El correo de bienvenida queda fuera del interruptor maestro, así que
        // email_sent depende solo de que se pidiera y de que el socio tenga email.
        return response()->json(array_merge($socio->toArray(), [
            'email_sent'   => $enviarBienvenida,
            'email_motivo' => ($sendEmail && !$enviarBienvenida) ? 'sin_email' : null,
        ]), 201);
    }

    private function mismoNombre(Socio $socio, array $datos): bool
    {
        $limpio = fn ($v) => mb_strtoupper(trim((string) $v));

        return $limpio($socio->nombre_socio) === $limpio($datos['nombre_socio'])
            && $limpio($socio->apellido_1) === $limpio($datos['apellido_1']);
    }

    /** Pestaña "Socios" del socio: las personas que él ha dado de alta. */
    public function getRegistrados($id)
    {
        $this->soloElPropioSocio($id);

        $registrados = Socio::join('socios_registrados as r', 'r.id_socio_registrado', '=', 'socios.id')
            ->where('r.id_socio', $id)
            ->whereNull('socios.password')
            ->orderBy('socios.nombre_socio')
            ->get([
                'socios.id', 'socios.dni', 'socios.nombre_socio', 'socios.apellido_1', 'socios.apellido_2',
                'socios.email', 'socios.telefono', 'socios.fecha_de_nacimiento', 'socios.sexo',
                'socios.direccion', 'socios.poblacion', 'socios.provincia', 'socios.codigo_postal',
            ]);

        return response()->json($registrados);
    }

    public function show($id)
    {
        $this->soloElPropioSocio($id);
        $socio = Socio::with(['socioComercial.comercial.sociedad'])->find($id);

        if (!$socio) {
            return response()->json(['message' => 'Socio not found'], 404);
        }

        // Aplanamos la estructura si es necesario para el frontend, o dejamos que el frontend lo maneje.
        // Vamos a devolver el objeto socio con las relaciones anidadas.
        // Para facilitar al frontend, podemos añadir campos calculados o simplemente usar los datos anidados.

        $data = $socio->toArray();

        // Añadimos información directa si existe la relación
        if ($socio->socioComercial && $socio->socioComercial->comercial) {
            $data['nombre_comercial'] = $socio->socioComercial->comercial->nombre;
            $data['id_comercial'] = $socio->socioComercial->comercial->id;
            if ($socio->socioComercial->comercial->sociedad) {
                $data['nombre_sociedad'] = $socio->socioComercial->comercial->sociedad->nombre;
            }
        }

        return response()->json($data);
    }

    public function update(Request $request, $id)
    {
        $this->soloElPropioOLosSuyos($id);
        $socio = Socio::findOrFail($id);
        $datos = $request->except(['updated_at']);
        $esSocio = auth()->user() instanceof Socio;
        if ($esSocio) {
            // Desde "Mis datos" un socio solo cambia sus datos personales: no su categoría, contraseña,
            // comercial ni vinculación; el DNI solo si aún no lo tiene (los registrados por la web llegan sin él).
            unset($datos['id'], $datos['categoria_id'], $datos['password'], $datos['id_comercial'], $datos['vinculado']);
            if (!empty($socio->dni)) {
                if (!empty($datos['dni']) && !Dni::equals($datos['dni'], $socio->dni)) {
                    return response()->json(['message' => 'El DNI no se puede cambiar. Si no es correcto, contacta con tu comercial.'], 422);
                }
                unset($datos['dni']);
            } elseif (!empty($datos['dni']) && Socio::where('dni', $datos['dni'])->where('id', '!=', $socio->id)->exists()) {
                return response()->json(['message' => 'Ese DNI ya está registrado. Contacta con tu comercial.'], 409);
            }
            // En la ficha de una persona que él registró, tampoco el correo de otro socio (ver store)
            if ((int) $socio->id !== (int) auth()->user()->id && !empty($datos['email'])
                && Socio::where('email', $datos['email'])->where('id', '!=', $socio->id)->exists()) {
                unset($datos['email']);
            }
        }
        $socio->update($datos);

        $socio_comercial = SocioComercial::where('id_socio', $id)->first();

        if ($request->id_comercial && !$esSocio) {
            if (!$socio_comercial) {
                SocioComercial::create([
                    'id_comercial' => $request->id_comercial,
                    'id_socio' => $id
                ]);
            } else {
                if ($socio_comercial->id_comercial != $request->id_comercial) {
                    $socio_comercial->update([
                        'id_comercial' => $request->id_comercial
                    ]);
                }
            }
        }

        return response()->json($socio);
    }

    public function destroy($id)
    {
        $this->soloElPropioSocio($id);
        $socio = Socio::findOrFail($id);

        $socioProductos = SocioProducto::where('id_socio', $id)->get();
        foreach ($socioProductos as $sp) {
            $tabla = strtolower($sp->letras_identificacion);
            if (\Illuminate\Support\Facades\Schema::hasTable($tabla)) {
                $isActive = \Illuminate\Support\Facades\DB::table($tabla)
                    ->where('id', $sp->id_producto)
                    ->where('anulado', 0)
                    ->exists();

                if ($isActive) {
                    return response()->json(['message' => 'No se puede eliminar el socio porque tiene pólizas o productos activos.'], 403);
                }
            }
        }

        DB::table('socios_registrados')->where('id_socio', $id)->orWhere('id_socio_registrado', $id)->delete();
        $socio->delete();
        return response()->json(null, 204);
    }

    public function getProductosBySocio($id, $id_tipo_producto)
    {
        $this->soloElPropioSocio($id);
        $tipoProducto = TipoProducto::find($id_tipo_producto);

        if (!$tipoProducto) {
            return response()->json(['error' => 'Tipo de producto no encontrado'], 404);
        }

        $letrasIdentificacion = $tipoProducto->letras_identificacion;

        if (!$letrasIdentificacion) {
            return response()->json(['error' => 'El tipo de producto no tiene letras de identificación'], 400);
        }

        if (!Schema::hasTable($letrasIdentificacion)) {
            return response()->json([]);
        }

        // Verificar si el tipo de producto está habilitado para la sociedad del socio
        $socio_comercial = SocioComercial::where('id_socio', $id)->with('comercial')->first();
        if ($socio_comercial && $socio_comercial->comercial && $socio_comercial->comercial->id_sociedad) {
            $habilitado = TipoProductoSociedad::where('id_sociedad', $socio_comercial->comercial->id_sociedad)
                ->where('id_tipo_producto', $id_tipo_producto)
                ->exists();

            if (!$habilitado) {
                return response()->json(['error' => 'No tiene permisos para ver este tipo de producto'], 403);
            }
        }

        $socio = Socio::find($id);
        if (!$socio) {
            return response()->json([]);
        }

        // Enlaces con las letras del producto o de sus subproductos, más los de polizasDelSocio
        $letrasTipo = DB::table('tipo_producto')->where('id', $tipoProducto->id)->orWhere('padre_id', $tipoProducto->id)
            ->pluck('letras_identificacion')->map(fn ($l) => strtolower($l))->all();
        $idsEnlazados = SocioProducto::where('id_socio', $id)
            ->whereIn(DB::raw('LOWER(letras_identificacion)'), $letrasTipo)
            ->pluck('id_producto');

        $productos = $this->polizasDelSocio($socio, $letrasIdentificacion, $idsEnlazados)->get();

        if ($productos->isEmpty()) {
            return response()->json([]);
        }

        $productos = \App\Http\Controllers\ProductoController::appendNumeroAnexos($letrasIdentificacion, $tipoProducto->id, $productos);

        // Obtener datos adicionales
        $categoria = Categoria::find($tipoProducto->categoria_id);

        // Obtener nombres de subproductos si es necesario
        // Asumimos que 'subproducto' puede guardar el ID del TipoProducto hijo
        $nombresSubproductos = [];
        $idsSubproductos = $productos->pluck('subproducto')->filter()->unique()->toArray();

        if (!empty($idsSubproductos)) {
            $nombresSubproductos = DB::table('tipo_producto')
                ->whereIn('id', $idsSubproductos)
                ->pluck('nombre', 'id')
                ->toArray();
        }

        // Obtener nombres de comerciales creadores
        $idsComerciales = $productos->pluck('comercial_creador_id')->filter()->unique()->toArray();
        $nombresComerciales = [];

        if (!empty($idsComerciales)) {
            $nombresComerciales = Comercial::whereIn('id', $idsComerciales)->pluck('nombre', 'id')->toArray();
        }

        foreach ($productos as $producto) {
            // El nombre es el de la propia póliza, que puede ser de un familiar. El del socio solo rellena las
            // que no lo tienen guardado: pisarlo siempre cambiaba el asegurado y repetía los apellidos.
            if (trim(($producto->nombre_socio ?? '') . ($producto->apellido_1 ?? '')) === '') {
                $producto->nombre_socio = $socio->nombre_socio;
                $producto->apellido_1 = $socio->apellido_1;
                $producto->apellido_2 = $socio->apellido_2;
            }
            $producto->nombre_tipo_producto = $tipoProducto->nombre;
            $producto->nombre_categoria = $categoria ? $categoria->nombre : '';

            // Asignar nombre del comercial creador
            if (isset($producto->comercial_creador_id) && isset($nombresComerciales[$producto->comercial_creador_id])) {
                $producto->nombre_comercial = $nombresComerciales[$producto->comercial_creador_id];
            } else {
                // Fallback: Si no tiene creador específico, usamos el nombre del comercial de la relación socio-comercial si existiera, 
                // pero como el usuario pide "comercial creador", dejaremos vacío o "N/A" si no hay dato.
                // Opcional: $producto->nombre_comercial = 'Desconocido';
                $producto->nombre_comercial = '';
            }


            // Si hay subproducto y tenemos su nombre mapeado (es decir, era un ID válido)
            if (isset($producto->subproducto) && isset($nombresSubproductos[$producto->subproducto])) {
                $producto->subproducto = $nombresSubproductos[$producto->subproducto];
            }
        }

        return response()->json($productos);
    }
}
