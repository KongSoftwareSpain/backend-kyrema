<?php

namespace Tests\Feature;

use App\Http\Controllers\AnexosController;
use App\Http\Controllers\ProductoController;
use App\Services\TarifasProgramadasService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\TablasDeCazador;
use Tests\TestCase;

/**
 * Cambio de precios programado: solo a partir de su fecha, sin tocar nada, y lo contratado antes
 * conserva su precio. Corre SIEMPRE sobre SQLite en memoria (ver phpunit.xml).
 */
class TarifasProgramadasTest extends TestCase
{
    private const K = 202;
    private const K1 = 203;
    private const KA = 10253;

    use TablasDeCazador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearTablasDeCazador();

        DB::table('tarifas_producto')->insert([
            $this->precio(self::K1, 33.33, 5.67, 39),
            $this->precio(self::KA, 16.5, 1.5, 18),
        ]);
        DB::table('tarifas_programadas')->insert([
            $this->precio(self::K1, 34.12, 6.68, 40.8) + ['vigente_desde' => '2027-01-01'],
            $this->precio(self::KA, 18.5, 1.5, 20) + ['vigente_desde' => '2027-01-01'],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function precio(int $tipo, float $base, float $extra, float $total): array
    {
        return ['tipo_producto_id' => $tipo, 'id_sociedad' => 1, 'precio_base' => $base, 'extra_1' => $extra, 'extra_2' => 0, 'extra_3' => 0, 'precio_total' => $total];
    }

    private function hoy(string $momento): void
    {
        Carbon::setTestNow(Carbon::parse($momento, 'Europe/Madrid'));
    }

    private function precioEnLaWeb(): float
    {
        $r = $this->getJson('/api/tarifas-producto/sociedad/1?tipo_producto_id=' . self::K1)->assertOk();
        return (float) $r->json('0.precio_total');
    }

    private function poliza(string $emision, float $total = 39, float $final = 39): int
    {
        return DB::table('producto_k')->insertGetId([
            'subproducto' => self::K1, 'sociedad_id' => 1, 'fecha_de_emisión' => $emision, 'codigo_producto' => 'X',
            'fecha_de_inicio' => '2026-01-10T00:00:00', 'fecha_de_fin' => '2027-01-09T23:59:00', 'tipo_de_pago' => 'Efectivo',
            'precio_base' => 33.33, 'extra_1' => 5.67, 'extra_2' => 0, 'extra_3' => 0, 'precio_total' => $total, 'precio_final' => $final,
        ]);
    }

    /** Lo que manda la web al guardar una edición: la tarifa vigente, no la guardada. */
    private function editar(int $id, float $final): object
    {
        $request = Request::create('/', 'POST', ['productoEditado' => [
            'id' => $id, 'subproducto' => self::K1, 'telefono' => '600000000',
            'precio_base' => 34.12, 'extra_1' => 6.68, 'extra_2' => 0, 'extra_3' => 0, 'precio_total' => 40.8, 'precio_final' => $final,
        ]]);
        app(ProductoController::class)->editarProducto('PRODUCTO_K', $request);
        return DB::table('producto_k')->find($id);
    }

    public function test_el_precio_cambia_solo_el_1_de_enero(): void
    {
        $this->hoy('2026-12-31 23:59:00');
        $this->assertEquals(39, $this->precioEnLaWeb());

        $this->hoy('2027-01-01 00:00:30');
        $this->assertEquals(40.8, $this->precioEnLaWeb());
        $this->assertSame(0, app(TarifasProgramadasService::class)->aplicarPendientes(), 'no se aplica dos veces');
    }

    public function test_editar_un_seguro_antiguo_no_le_cambia_el_precio(): void
    {
        $id = $this->poliza('2026-12-20T10:00:00', 39, 57);
        $anexo = DB::table('anexos_ka')->insertGetId(['producto_id' => $id, 'fecha_de_emisión' => '2026-12-20T10:00:00', 'precio_total' => 18]);
        $this->hoy('2027-01-05 10:00:00');
        app(TarifasProgramadasService::class)->aplicarPendientes();

        $guardado = $this->editar($id, 60.8); // 40,80 + anexo a 20
        $this->assertEquals(39, $guardado->precio_total);
        $this->assertEquals(5.67, $guardado->extra_1);
        $this->assertSame('600000000', $guardado->telefono);

        $tipo = ['id' => self::KA, 'letras_identificacion' => 'ANEXOS_KA'] + array_fill_keys(array_map(fn ($i) => "plantilla_path_$i", range(1, 8)), null);
        $tarifaNueva = ['precio_base' => 18.5, 'extra_1' => 1.5, 'extra_2' => 0, 'extra_3' => 0, 'precio_total' => 20];
        $respuesta = app(AnexosController::class)->conectarAnexosConProducto($id, Request::create('/', 'POST', ['anexos' => [
            ['id' => $anexo, 'tipo_anexo' => $tipo, 'formato' => [], 'tarifas' => $tarifaNueva],
            ['id' => '', 'tipo_anexo' => $tipo, 'formato' => [], 'tarifas' => $tarifaNueva],
        ]]));

        $this->assertSame(200, $respuesta->getStatusCode(), (string) $respuesta->getContent());
        $this->assertEquals([18, 20], DB::table('anexos_ka')->orderBy('id')->pluck('precio_total')->map(fn ($p) => (float) $p)->all(), 'el de antes a 18, el nuevo a 20');
        $this->assertEquals(39 + 18 + 20, DB::table('producto_k')->find($id)->precio_final);
    }

    public function test_un_seguro_hecho_en_2027_se_edita_con_el_precio_nuevo(): void
    {
        $this->hoy('2027-01-05 10:00:00');
        app(TarifasProgramadasService::class)->aplicarPendientes();
        $id = $this->poliza('2027-01-02T10:00:00');

        $this->assertEquals(40.8, $this->editar($id, 40.8)->precio_total);
    }

    public function test_regenerar_y_renovar(): void
    {
        $antiguo = $this->poliza('2026-12-20T10:00:00', 39, 57);
        DB::table('anexos_ka')->insert(['producto_id' => $antiguo, 'fecha_de_emisión' => '2026-12-20T10:00:00', 'precio_total' => 18]);
        $this->hoy('2027-01-05 10:00:00');
        app(TarifasProgramadasService::class)->aplicarPendientes();

        app(ProductoController::class)->regenerarDatosInstancia('PRODUCTO_K', $antiguo);
        $this->assertEquals(39, DB::table('producto_k')->find($antiguo)->precio_total);
        $this->assertEquals(57, DB::table('producto_k')->find($antiguo)->precio_final);

        $respuesta = app(ProductoController::class)->renovarProductosEnPaquete('PRODUCTO_K', Request::create('/', 'POST', ['ids' => [$antiguo]]));
        $nuevo = DB::table('producto_k')->where('id', '!=', $antiguo)->first();
        $this->assertNotNull($nuevo, (string) $respuesta->getContent());
        $this->assertEquals(40.8, $nuevo->precio_total, 'la renovación se contrata hoy: precio nuevo');
        $this->assertEquals(40.8 + 20, $nuevo->precio_final);
        $this->assertEquals(20, DB::table('anexos_ka')->where('producto_id', $nuevo->id)->value('precio_total'));
        $this->assertEquals(39, DB::table('producto_k')->find($antiguo)->precio_total, 'el original no se toca');
    }
}
