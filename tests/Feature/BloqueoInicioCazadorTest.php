<?php

namespace Tests\Feature;

use App\Http\Controllers\AnexosController;
use App\Http\Controllers\ProductoController;
use App\Services\BloqueoInicioCazadorService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\TablasDeCazador;
use Tests\TestCase;

/**
 * Bloqueo pedido por Canama: hasta el 31/12/2026 no se dan de alta seguros de cazador ni anexos que
 * empiecen después de esa fecha, y se desbloquea solo a las 00:00 del 1 de enero.
 * Corre SIEMPRE sobre SQLite en memoria (ver phpunit.xml).
 */
class BloqueoInicioCazadorTest extends TestCase
{
    use TablasDeCazador;

    private const K = 202;
    private const K1 = 203;
    private const KA = 10253;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearTablasDeCazador();
        $this->hoy('2026-12-15 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hoy(string $momento): void
    {
        Carbon::setTestNow(Carbon::parse($momento, 'Europe/Madrid'));
    }

    private function poliza(string $inicio, string $fin): int
    {
        return DB::table('producto_k')->insertGetId([
            'subproducto' => self::K1, 'sociedad_id' => 1, 'fecha_de_emisión' => '2026-12-01T10:00:00', 'codigo_producto' => 'X',
            'fecha_de_inicio' => $inicio, 'fecha_de_fin' => $fin, 'tipo_de_pago' => 'Efectivo',
            'precio_base' => 33.33, 'extra_1' => 5.67, 'extra_2' => 0, 'extra_3' => 0, 'precio_total' => 39, 'precio_final' => 39,
        ]);
    }

    public function test_se_desbloquea_solo_a_medianoche_del_31_al_1(): void
    {
        $bloqueo = app(BloqueoInicioCazadorService::class);

        $this->hoy('2026-12-31 23:59:59');
        $this->assertTrue($bloqueo->aplicaA('producto_k'));
        $this->assertFalse($bloqueo->aplicaA('producto_c'), 'solo afecta al seguro de cazador');

        $this->hoy('2027-01-01 00:00:00');
        $this->assertFalse($bloqueo->aplicaA('producto_k'));
        $bloqueo->comprobar('producto_k', '2027-03-01'); // ya no lanza nada
    }

    public function test_el_31_de_diciembre_si_vale_y_el_1_de_enero_no(): void
    {
        $bloqueo = app(BloqueoInicioCazadorService::class);

        $bloqueo->comprobar('producto_k', '2026-12-31');
        $bloqueo->comprobar('producto_k', '2026-12-31T23:59:00');
        $bloqueo->comprobar('producto_c', '2027-06-01'); // otro producto: sin bloqueo

        $this->expectException(\DomainException::class);
        $bloqueo->comprobar('producto_k', '2027-01-01');
    }

    public function test_no_se_puede_dar_de_alta_un_seguro_que_empiece_en_2027(): void
    {
        $respuesta = app(ProductoController::class)->crearProducto('PRODUCTO_K1', Request::create('/', 'POST', ['nuevoProducto' => [
            'mediante_pagina_web' => false,
            'fecha_de_inicio' => '2027-01-01',
            'fecha_de_fin' => '2027-12-31',
        ]]));

        $this->assertSame(422, $respuesta->getStatusCode());
        $this->assertStringContainsString('31 de diciembre de 2026', $respuesta->getData(true)['error']);
        $this->assertSame(0, DB::table('producto_k')->count());
    }

    public function test_la_renovacion_que_empezaria_en_2027_se_omite_y_la_de_2026_no(): void
    {
        $empezariaEn2027 = $this->poliza('2026-01-01T00:00:00', '2026-12-31T23:59:00');
        $empiezaEn2026 = $this->poliza('2025-12-20T00:00:00', '2026-12-20T23:59:00');

        $r = app(ProductoController::class)->renovarProductosEnPaquete('PRODUCTO_K', Request::create('/', 'POST', ['ids' => [$empezariaEn2027, $empiezaEn2026]]))->getData(true);

        $this->assertSame([$empezariaEn2027], array_column($r['omitidos'], 'id'));
        $this->assertSame([], $r['errores']);
        $this->assertCount(1, $r['renovados']);
        $this->assertSame(3, DB::table('producto_k')->count());
        $this->assertSame('2026-12-21', substr(DB::table('producto_k')->where('id', '>', $empiezaEn2026)->value('fecha_de_inicio'), 0, 10));

        // Pasada la medianoche del 31 al 1, ya se puede renovar la que quedó fuera.
        $this->hoy('2027-01-01 00:00:30');
        $r = app(ProductoController::class)->renovarProductosEnPaquete('PRODUCTO_K', Request::create('/', 'POST', ['ids' => [$empezariaEn2027]]))->getData(true);
        $this->assertSame([], $r['omitidos']);
        $this->assertCount(1, $r['renovados']);
    }

    private function editar(int $id, array $cambios, bool $admin = true): \Illuminate\Http\JsonResponse
    {
        $request = Request::create('/', 'POST', ['productoEditado' => ['id' => $id] + $cambios]);
        $request->setUserResolver(fn () => (object) ['id_sociedad' => $admin ? 1 : 2]);

        return app(ProductoController::class)->editarProducto('PRODUCTO_K', $request);
    }

    public function test_el_administrador_no_puede_mover_el_inicio_a_2027(): void
    {
        $id = $this->poliza('2026-12-10T00:00:00', '2027-12-09T23:59:00');

        $this->assertSame(422, $this->editar($id, ['fecha_de_inicio' => '2027-01-10'])->getStatusCode());
        $this->assertSame('2026-12-10', substr(DB::table('producto_k')->find($id)->fecha_de_inicio, 0, 10));

        $this->assertSame(200, $this->editar($id, ['fecha_de_inicio' => '2026-12-28'])->getStatusCode());
        $this->assertSame('2026-12-28', substr(DB::table('producto_k')->find($id)->fecha_de_inicio, 0, 10));
    }

    public function test_un_seguro_que_ya_empezaba_en_2027_se_sigue_pudiendo_editar(): void
    {
        $id = $this->poliza('2027-02-01T00:00:00', '2028-01-31T23:59:00');

        // El formulario reenvía la fecha de inicio tal cual: mismo día, no es un cambio de inicio.
        $this->assertSame(200, $this->editar($id, ['fecha_de_inicio' => '2027-02-01', 'telefono' => '600000000'])->getStatusCode());
        $this->assertSame('600000000', DB::table('producto_k')->find($id)->telefono);
    }

    private function conectarAnexo(int $idPoliza, ?string $inicio): \Illuminate\Http\JsonResponse
    {
        $tipo = ['id' => self::KA, 'letras_identificacion' => 'ANEXOS_KA'] + array_fill_keys(array_map(fn ($i) => "plantilla_path_$i", range(1, 8)), null);
        $tarifa = ['precio_base' => 16.5, 'extra_1' => 1.5, 'extra_2' => 0, 'extra_3' => 0, 'precio_total' => 18];

        return app(AnexosController::class)->conectarAnexosConProducto($idPoliza, Request::create('/', 'POST', ['anexos' => [
            ['id' => '', 'tipo_anexo' => $tipo, 'formato' => $inicio ? ['fecha_de_inicio' => $inicio] : [], 'tarifas' => $tarifa],
        ]]));
    }

    public function test_un_anexo_no_puede_empezar_en_2027_hasta_el_1_de_enero(): void
    {
        $id = $this->poliza('2026-12-10T00:00:00', '2027-12-09T23:59:00');

        $respuesta = $this->conectarAnexo($id, '2027-01-05');
        $this->assertSame(422, $respuesta->getStatusCode(), (string) $respuesta->getContent());
        $this->assertSame(0, DB::table('anexos_ka')->count());

        $this->assertSame(200, $this->conectarAnexo($id, '2026-12-30')->getStatusCode());
        $this->assertSame(1, DB::table('anexos_ka')->count());

        $this->hoy('2027-01-01 00:00:30');
        $this->assertSame(200, $this->conectarAnexo($id, '2027-01-05')->getStatusCode());
        $this->assertSame(2, DB::table('anexos_ka')->count());
    }

    public function test_un_anexo_sin_fecha_propia_hereda_el_inicio_del_seguro_y_pasa_si_es_de_2026(): void
    {
        $id = $this->poliza('2026-12-10T00:00:00', '2027-12-09T23:59:00');

        $this->assertSame(200, $this->conectarAnexo($id, null)->getStatusCode());
    }
}
