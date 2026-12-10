<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CampoController;
use App\Http\Controllers\TipoProductoController;
use App\Http\Controllers\SociedadController;
use App\Http\Controllers\TipoProductoSociedadController;
use App\Http\Controllers\ComercialController;
use App\Http\Controllers\ComercialComisionController;
use App\Http\Controllers\TipoAnexoController;
use App\Http\Controllers\CampoAnexoController;
use App\Http\Controllers\TarifaProductoController;
use App\Http\Controllers\EscaladoAnexoController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\NavController;
use App\Http\Controllers\AnuladosController;
use App\Http\Controllers\AnexosController;
use App\Http\Controllers\TipoPagoController;
use App\Http\Controllers\TipoPagoProductoSociedadController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\CompaniaController;
use App\Http\Controllers\PolizaController;
use App\Http\Controllers\SocioController;
use App\Http\Controllers\CategoriaController;
use App\Http\Controllers\ReferenciaSecuenciaController;
use App\Http\Controllers\Payments\RemesaController;
use App\Http\Controllers\SociedadComisionController;
use App\Http\Controllers\TarifaAnexoController;
use App\Http\Controllers\PagoExportController;
use App\Http\Controllers\Health\HealthController;
use App\Http\Controllers\Notifications\NotificationsController;
use App\Http\Controllers\BlobController;
use App\Http\Controllers\Payments\RedsysWebhookController;
use App\Http\Controllers\Payments\RedsysInsiteController;
use App\Http\Controllers\AvisoCaducidadController;
use App\Http\Controllers\ConfiguracionEnvioCorreosController;
use App\Http\Controllers\PerfilEnvioAvisoController;
use App\Http\Controllers\AvisosSocioExclusionController;

// Route::get('/productos/{letras_identificativas}', [ProductoController::class, 'getProductosPorTipo']);
Route::post('password/email', [ForgotPasswordController::class, 'sendResetLinkEmail']);
Route::post('password/reset', [ResetPasswordController::class, 'reset']);
Route::post('auth/login', [AuthController::class, 'login']);
Route::post('auth/login/socio', [AuthController::class, 'loginSocio']);
Route::post('auth/register/socio', [AuthController::class, 'registerSocio']);

Route::get('health', [HealthController::class, 'check']);

// Para poder obtener el logo de la categoría para el login
// Lista pública (id, nombre, logo) para el desplegable de acceso de socios en el login
Route::get('categorias-acceso', [CategoriaController::class, 'listaAcceso']);
Route::get('categorias/{id}', [CategoriaController::class, 'show']);

// Para obtener los datos de los productos para pagina sin autenticación
Route::get('sociedad/comercial/{comercial_id}', [SociedadController::class, 'getSociedadPorComercial']);
Route::get('comercial/{id}', [ComercialController::class, 'show']);
Route::get('tipo-producto/{letras}', [TipoProductoController::class, 'getByLetras']);
// La página de contratación directa filtra los subproductos por sociedad sin sesión: si exigiera
// token, el 401 del interceptor mandaría al cliente final a /login.
Route::get('tipos-producto/sociedad/{id_sociedad}', [TipoProductoController::class, 'getTiposProductoPorSociedad']);
Route::get('campos', [CampoController::class, 'getByTipoProducto']);
// Tarifa por tipoProducto y Sociedad
Route::get('tarifas-producto/sociedad/{id_sociedad}', [TarifaProductoController::class, 'getTarifaPorSociedadAndTipoProducto']);

Route::get('opciones/{id_campo}', [CampoController::class, 'getOpcionesPorCampo']);
Route::get('sociedad/{sociedad_id}/hijas/tipo-producto/{letras_identificacion}', [SociedadController::class, 'getSociedadesHijasPorTipoProducto']);
Route::get('tipo_pago_producto_sociedad/sociedad/{sociedad_id}/tipo-producto/{tipo_producto_id}', [TipoPagoProductoSociedadController::class, 'getTiposPagoPorSociedadYTipoProducto']);
Route::get('comerciales/sociedad/{id_sociedad}', [ComercialController::class, 'getComercialesPorSociedad']);

// Redsys
// 2️⃣ Notificación del TPV (webhook)
// Redsys llama automáticamente a esta URL (no el usuario)
// Es importante que sea accesible públicamente por HTTPS
Route::post('/payments/redsys/notify', [RedsysInsiteController::class, 'notify'])
    ->name('redsys.notify');

// La llama la página puente de kyrema.org (servidor a servidor) para canjear el token
// de un solo uso y obtener los campos Ds_* firmados. No pasa por el navegador del cliente.
Route::get('/payments/redsys/form/{token}', [RedsysInsiteController::class, 'form'])
    ->name('redsys.form');


Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('productos/{letrasIdentificacion}', [ProductoController::class, 'getProductosByTipoAndSociedades']);
    Route::get('historial/{letrasIdentificacion}', [ProductoController::class, 'getHistorialProductosByTipoAndSociedades']);
    Route::get('productos/{letrasIdentificacion}/comercial/{comercial_id}', [ProductoController::class, 'getProductosByTipoAndComercial']);
    Route::get('historial/{letrasIdentificacion}/comercial/{comercial_id}', [ProductoController::class, 'getHistorialProductosByTipoAndComercial']);

    // ANULADOS
    Route::get('anulados/{letrasIdentificacion}', [AnuladosController::class, 'getAnulados']);
    Route::get('proximos-a-caducar/{letrasIdentificacion}', [ProductoController::class, 'getProductosProximosACaducar']);


    Route::post('crear-producto/{letrasIdentificacion}', [ProductoController::class, 'crearProducto']);
    Route::post('renovar-productos/{letrasIdentificacion}', [ProductoController::class, 'renovarProductosEnPaquete']);
    Route::post('editar-producto/{letrasIdentificacion}', [ProductoController::class, 'editarProducto']);
    Route::post('anular-producto/{letrasIdentificacion}', [AnuladosController::class, 'anularProducto']);
    Route::delete('eliminar-producto/{letrasIdentificacion}', [ProductoController::class, 'eliminarProducto']);
    Route::get('duraciones/{nombreTabla}', [ProductoController::class, 'getDuraciones']);


    Route::post('crear-tipo-producto', [ProductoController::class, 'crearTipoProducto']);
    Route::post('subir-plantilla/{id_tipo_producto}/{page}', [ProductoController::class, 'subirPlantilla']);
    Route::delete('borrar-plantilla/{id_tipo_producto}/{page}', [ProductoController::class, 'borrarPlantilla']);


    Route::get('descargar-plantilla/{letrasIdentificacion}/id/{id}', [ExportController::class, 'exportToPdf']);
    Route::get('plantilla-base64', [ExportController::class, 'getPlantillaBase64']);

    Route::put('campos-update/{id_tipo_producto}', [CampoController::class, 'updatePorTipoProducto']);
    Route::post('add-campos/{id_tipo_producto}', [CampoController::class, 'addCampos']);
    Route::post('create-campo-opciones/{id_tipo_producto}', [CampoController::class, 'createCampoConOpcionesHTTP']);
    Route::put('update-campo-opciones/{id}', [CampoController::class, 'updateCampoConOpciones']);
    Route::get('campos-certificado/{id}', [CampoController::class, 'fetchCamposCertificado']);
    Route::get('logos/tipo-producto/{id}', [CampoController::class, 'fetchCamposLogos']);

    // Endpoint específico para borrar un campo (caso subproducto duplicado)
    Route::delete('/campos/{id}', [CampoController::class, 'deleteCampo']);

    Route::get('tipos-producto/all', [TipoProductoController::class, 'index']);
    Route::get('tipo-producto/show/{id}', [TipoProductoController::class, 'show']);
    Route::put('tipo-producto/{id}', [TipoProductoController::class, 'update']);
    Route::put('tipo-producto/edit/{id}', [TipoProductoController::class, 'updateTipoProducto']);
    Route::get('logos/tipo-producto/{id_tipo_producto}', [TipoProductoController::class, 'getLogosPorTipoProducto']);
    Route::delete('tipo-producto/delete/{id}', [TipoProductoController::class, 'destroy']);
    Route::get('subproductos/padre/{id}', [TipoProductoController::class, 'getSubproductosPorPadreId']);
    Route::patch('tipo-producto/{id}/estado', [TipoProductoController::class, 'cambiarEstado']);


    Route::get('sociedad/{id}', [SociedadController::class, 'show']);
    Route::get('sociedad/{id_sociedad}/segundo-nivel', [SociedadController::class, 'getSocietySecondLevel']);
    Route::get('sociedad/hijas/{id}', [SociedadController::class, 'getSociedadesHijas']);
    Route::post('sociedad', [SociedadController::class, 'store']);
    Route::delete('sociedad/{id}', [SociedadController::class, 'destroy']);
    Route::put('sociedad/{id}', [SociedadController::class, 'update']);
    Route::put('sociedad/{id}/permisos', [SociedadController::class, 'updatePermisos']);
    Route::get('sociedades/padres', [SociedadController::class, 'getSociedadesPadres']);
    Route::get('sociedades', [SociedadController::class, 'index']);



    // Gestiona todas las solicitudes de la conexion entre TipoProducto y Sociedad
    Route::post('tipo-producto-sociedad', [TipoProductoSociedadController::class, 'store']);
    Route::post('sociedad/{sociedad_padre_id}/hija/{sociedad_hija_id}', [TipoProductoSociedadController::class, 'transferirTiposProductos']);

    Route::get('comerciales/all', [ComercialController::class, 'getAllUsers']);
    Route::get('comerciales/responsables', [ComercialController::class, 'getResponsables']);
    Route::post('comercial', [ComercialController::class, 'store']);
    Route::put('comercial/{id}', [ComercialController::class, 'update']);
    Route::post('comercial/{id}', [ComercialController::class, 'update']); // method spoofing para FormData
    Route::delete('comercial/{id}', [ComercialController::class, 'destroy']);


    Route::put('comercial/{id}', [ComercialController::class, 'update']);
    Route::post('comercial', [ComercialController::class, 'store']);

    Route::get('comisiones/comercial/{id}', [ComercialComisionController::class, 'index']);
    Route::get('comisiones/sociedad/{id}', [SociedadComisionController::class, 'index']);
    Route::put('comisiones/comercial/{id}', [ComercialComisionController::class, 'store']);
    Route::put('comisiones/sociedad/{id}', [SociedadComisionController::class, 'store']);

    Route::post('comisiones-total-price/sociedad/{sociedadId}', [SociedadComisionController::class, 'getTotalPrice']);
    Route::post('comisiones-total-price/comercial/{sociedadId}', [SociedadComisionController::class, 'getTotalPriceForCommercial']);


    // ANEXOS:
    Route::get('anexos/sociedad/{id_sociedad}', [AnexosController::class, 'getAnexosPorSociedad']);

    Route::get('anexos/{id}', [AnexosController::class, 'show']);

    Route::get('anexos/{id_tipo_producto}/producto/{id_producto}', [AnexosController::class, 'getAnexosPorProducto']);
    // Conectar anexo con producto:
    Route::post('anexos/{id_producto}', [AnexosController::class, 'conectarAnexosConProducto']);

    // Eliminar una INSTANCIA de anexo (fila de la tabla ANEXOS_*) de un producto:
    Route::delete('anexos/instancia/{letrasIdentificacion}/{id}', [AnexosController::class, 'eliminarAnexoInstancia']);

    //Tipo anexo:
    Route::delete('anexos/{id}', [AnexosController::class, 'destroy']);

    // Crear tipo anexo:
    Route::post('anexos', [AnexosController::class, 'createTipoAnexo']);
    // Subir plantilla:
    Route::post('subir-plantilla-anexo/{letrasIdentificacion}', [AnexosController::class, 'subirPlantillaAnexo']);

    // Descargar plantilla anexo:
    Route::get('descargar-plantilla-anexo/{tipoAnexoId}', [ExportController::class, 'exportAnexoExcelToPdf']);

    // LOGOS:
    Route::get('logo/{tipoLogo}/{entidad_id}', [ExportController::class, 'getLogoBase64']);

    //ANEXOS BLOQUEADOS
    Route::get('anexos-bloqueados/{tipo_producto_asociado}', [AnexosController::class, 'getAnexosBloqueados']);
    Route::post('anexos-bloqueados', [AnexosController::class, 'saveAnexosBloqueados']);


    Route::get('anexos/tipo-producto/{id_tipo_producto}', [AnexosController::class, 'getTipoAnexosPorTipoProducto']);


    Route::get('tipos-anexo/all', [TipoAnexoController::class, 'index']);
    Route::apiResource('campos-anexo', CampoAnexoController::class);

    Route::get('campos-anexo/tipo-anexo/{id_tipo_anexo}', [CampoAnexoController::class, 'getCamposPorTipoAnexo']);



    // Todas las tarifas por sociedad
    Route::get('tarifas/sociedad/{id_sociedad}', [TarifaProductoController::class, 'getTarifaPorSociedad']);
    // Set tarifa por sociedad y tipoProducto
    Route::post('tarifa-producto/sociedad', [TarifaProductoController::class, 'store']);

    Route::put('tarifa/sociedad/{id_sociedad}', [TarifaProductoController::class, 'updateTarifaPorSociedad']);
    Route::post('tarifa/sociedad/{id_sociedad}', [TarifaProductoController::class, 'createTarifaPorSociedad']);

    // Route::apiResource('tarifas-producto', TarifaProductoController::class);
    // Route::apiResource('tarifas-anexo', TarifaAnexoController::class);

    Route::post('tarifa-anexo/sociedad', [TarifaAnexoController::class, 'store']);
    Route::get('tarifa-anexo/sociedad/{id_sociedad}/tipo-anexo/{id_tipo_anexo}', [TarifaAnexoController::class, 'getTarifaPorSociedadAndTipoAnexo']);

    // TIPOS PAGO:
    Route::get('tipos-pago/all', [TipoPagoController::class, 'index']);
    Route::post('tipo_pago_producto_sociedad', [TipoPagoProductoSociedadController::class, 'store']);
    Route::get('tipo_pago_producto_sociedad/sociedad/{id_sociedad}', [TipoPagoProductoSociedadController::class, 'getTiposPagoPorSociedad']);
    Route::post('sociedad/{sociedad_padre_id}/hija/{sociedad_hija_id}/tipos-pago', [TipoPagoProductoSociedadController::class, 'transferirTiposPago']);



    // PAGOS:
    // GENERAR LA REFERENCIA DURANTE EL PAGO (No puede haber un producto 'sin pagar')
    Route::get('generar-referencia/{letras}', [ReferenciaSecuenciaController::class, 'generateReference']);

    // Giro bancario
    Route::post('pago/giro-bancario', [RemesaController::class, 'storeGiroBancario']);
    Route::post('pago/giro-bancario/fecha-cobro', [RemesaController::class, 'guardarFechaCobro']);
    Route::post('pago/generar-xml-q-19', [RemesaController::class, 'generarQ19']);

    Route::get('pago/downloads/{tipoPago}', [RemesaController::class, 'getDescargas']);

    // Redsys
    Route::prefix('payments')->group(function () {
        // ===========================================================
        // REDSYS InSite
        // ===========================================================
        Route::prefix('redsys')->group(function () {

            // 1️⃣ Iniciar pago: el frontend llama a esta ruta
            // Devuelve: redirectUrl (https://kyrema.org/pago/{token}) para redirección completa
            Route::post('/insite/start', [RedsysInsiteController::class, 'start'])
                ->name('redsys.insite.start');

            // Consultada por /pago/resultado en Angular al volver de kyrema.org.
            Route::get('/order/{order}/status', [RedsysInsiteController::class, 'orderStatus'])
                ->name('redsys.order.status');

            // 3️⃣ (Opcional) Rutas de OK / KO (no las usarás en InSite)
            // Redsys las usa solo si trabajas con redirección tradicional
            // Puedes dejarlas para evitar errores si Redsys las requiere, aunque no redirijas al usuario.
            Route::get('/ok', fn() => response()->json(['status' => 'ok']))->name('redsys.ok');
            Route::get('/ko', fn() => response()->json(['status' => 'ko']))->name('redsys.ko');
        });
    });

    Route::get('/payments/{pago}/status', function (App\Models\Payments\Pago $pago) {
        return response()->json(['estado' => $pago->estado]);
    });

    Route::get('producto/{letrasIdentificacion}/id/{id}', [ProductoController::class, 'show']);
    Route::post('productos/{letrasIdentificacion}/{id}/regenerar', [ProductoController::class, 'regenerarDatosInstancia']);

    Route::post('pago/generate-csv', [PagoExportController::class, 'exportarPagos']);

    // COMPAÑIAS:

    Route::get('companies', [CompaniaController::class, 'getAll']);
    Route::get('companies/{id}', [CompaniaController::class, 'getCompanyById']);
    Route::post('companies', [CompaniaController::class, 'createCompany']);
    Route::put('companies/{id}', [CompaniaController::class, 'updateCompany']);
    Route::delete('companies/{id}', [CompaniaController::class, 'deleteCompany']);

    // POLIZAS:

    Route::get('company/{id}/polizas', [PolizaController::class, 'getPolizasByCompany']);
    Route::get('poliza/{id}', [PolizaController::class, 'getPolizaById']);
    Route::post('poliza', [PolizaController::class, 'store']);
    Route::post('poliza/{id}', [PolizaController::class, 'update']);
    Route::delete('poliza/{id}', [PolizaController::class, 'destroy']);
    Route::get('polizas/tipo-producto/{id}', [PolizaController::class, 'getPolizasByTipoProducto']);
    Route::put('polizas/tipo-producto/{id}', [PolizaController::class, 'updatePolizas']);
    Route::get('descargar-poliza/{id}', [PolizaController::class, 'downloadPoliza']);


    Route::apiResource('escalado-anexos', EscaladoAnexoController::class);

    Route::get('/nav/{id_sociedad}/{responsable}', [NavController::class, 'getNavegacion']);
    Route::get('/nav-socio/{categoria}/socio/{socio_id}', [NavController::class, 'getNavegacionSocio']);
    Route::get('informes/productos/{id_sociedad}', [NavController::class, 'getProductosInforme']);
    Route::get('/exportar-pagos', [PagoExportController::class, 'exportarPagos']);

    // Interruptor maestro: activa/desactiva el envío de TODOS los correos de la app
    Route::get('configuracion-correos', [ConfiguracionEnvioCorreosController::class, 'show']);
    Route::put('configuracion-correos', [ConfiguracionEnvioCorreosController::class, 'update']);

    // Avisos de caducidad: histórico, fallidos y prueba de envío
    Route::get('avisos-caducidad/historial', [AvisoCaducidadController::class, 'historial']);
    Route::get('avisos-caducidad/fallidos', [AvisoCaducidadController::class, 'fallidos']);
    Route::post('avisos-caducidad/prueba', [AvisoCaducidadController::class, 'enviarPrueba']);

    // Socios excluidos de avisos (opt-out global, independiente de los perfiles)
    Route::get('avisos-caducidad/socios-excluidos', [AvisosSocioExclusionController::class, 'index']);
    Route::post('avisos-caducidad/socios-excluidos', [AvisosSocioExclusionController::class, 'store']);
    Route::delete('avisos-caducidad/socios-excluidos/{id}', [AvisosSocioExclusionController::class, 'destroy']);

    // Perfiles de envío de avisos
    Route::get('perfiles-envio-avisos/opciones', [PerfilEnvioAvisoController::class, 'opciones']);
    Route::get('perfiles-envio-avisos', [PerfilEnvioAvisoController::class, 'index']);
    Route::post('perfiles-envio-avisos', [PerfilEnvioAvisoController::class, 'store']);
    Route::put('perfiles-envio-avisos/{id}', [PerfilEnvioAvisoController::class, 'update']);
    Route::delete('perfiles-envio-avisos/{id}', [PerfilEnvioAvisoController::class, 'destroy']);
    // "Forzar envío" en dos pasos: previsualizar (no envía nada) y confirmar (encola)
    Route::post('perfiles-envio-avisos/{id}/forzar/previsualizar', [PerfilEnvioAvisoController::class, 'previsualizarForzado']);
    Route::post('perfiles-envio-avisos/{id}/forzar', [PerfilEnvioAvisoController::class, 'forzar']);


    // SOCIOS:
    Route::get('socios', [SocioController::class, 'index']);
    Route::get('socios/buscar', [SocioController::class, 'buscar']);
    Route::get('socio/{id}', [SocioController::class, 'show']);
    Route::get('socio/{dni}/categoria/{categoria_id}', [SocioController::class, 'getAsegurado']);
    Route::post('socio/categoria/{categoria_id}', [SocioController::class, 'store']);
    Route::put('socio/{id}', [SocioController::class, 'update']);
    Route::delete('socio/{id}', [SocioController::class, 'destroy']);
    Route::get('socios/comercial/{id_comercial}', [SocioController::class, 'getSociosByComercial']);

    Route::get('socio/{id}/productos/{id_tipo_producto}', [SocioController::class, 'getProductosBySocio']);
    Route::get('socio/{id}/registrados', [SocioController::class, 'getRegistrados']);
    Route::get('socio/{id}/polizas', [SocioController::class, 'getPolizasBySocio']);

    // CATEGORIAS:
    Route::get('categorias', [CategoriaController::class, 'index']);
    Route::post('categorias', [CategoriaController::class, 'store']);
    Route::post('categorias/{id}', [CategoriaController::class, 'update']);

    // INFORMES:
    Route::get('reports', [ExportController::class, 'getReportData']);
    Route::get('reports-anexos', [ExportController::class, 'getReportDataAnexos']);


    // NOTIFICACIONES:
    Route::post('/notify-product-change', [NotificationsController::class, 'notifyProductChange']);

    // BLOBS AZURE SAS:
    Route::match(['get', 'post'], '/blob/upload-sas', [BlobController::class, 'getPdfUploadSasForProduct']);
    Route::get('/blob/read-url', [BlobController::class, 'getReadSasByBlobName']);
    Route::get('/blob/read-url/anexo', [BlobController::class, 'getReadSasForAnexoByBlobName']);
    Route::post('/producto/{letras_identificacion}/id/{id}/documento', [ProductoController::class, 'setBlobNameForProductId']);
});
