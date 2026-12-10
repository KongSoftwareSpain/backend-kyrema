<?php

namespace Tests\Feature;

use App\Http\Controllers\SocioController;
use App\Models\Comercial;
use App\Models\Socio;
use Illuminate\Database\Schema\Blueprint;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Un socio con sesión (el registro es público) no puede leer ni tocar los datos de otros socios.
 * Corre SIEMPRE sobre SQLite en memoria (ver phpunit.xml).
 */
class SocioSoloSusDatosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->fail('Estos tests solo pueden correr sobre SQLite en memoria (revisa phpunit.xml).');
        }
        Schema::create('socios', function (Blueprint $t) {
            $t->id();
            $t->string('dni')->nullable();
            $t->string('nombre_socio')->nullable();
            $t->string('apellido_1')->nullable();
            $t->string('apellido_2')->nullable();
            $t->unsignedBigInteger('categoria_id')->nullable();
            $t->timestamps();
        });
        Schema::create('socios_productos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_socio');
            $t->unsignedBigInteger('id_producto');
            $t->string('letras_identificacion');
        });
        Schema::create('socios_comerciales', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_socio');
            $t->unsignedBigInteger('id_comercial');
        });
        Schema::create('categorias', function (Blueprint $t) {
            $t->id();
            $t->string('nombre')->nullable();
        });
        Schema::create('tipo_producto', function (Blueprint $t) {
            $t->id();
            $t->string('letras_identificacion')->nullable();
            $t->string('nombre')->nullable();
            $t->unsignedBigInteger('padre_id')->nullable();
            $t->unsignedBigInteger('categoria_id')->nullable();
            $t->unsignedBigInteger('tipo_producto_asociado')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('producto_k', function (Blueprint $t) {
            $t->id();
            $t->string('codigo_producto')->nullable();
            $t->string('dni')->nullable();
            $t->unsignedBigInteger('socio_id')->nullable();
            $t->string('fecha_de_inicio')->nullable();
            $t->string('nombre_socio')->nullable();
            $t->string('apellido_1')->nullable();
            $t->string('apellido_2')->nullable();
        });
        (require database_path('migrations/2026_12_10_000001_create_socios_registrados_table.php'))->up();
        DB::table('socios')->insert([
            ['id' => 1, 'dni' => '11111111H', 'nombre_socio' => 'Yo', 'categoria_id' => 3],
            ['id' => 2, 'dni' => '22222222J', 'nombre_socio' => 'Otro', 'categoria_id' => 3],
        ]);
        DB::table('tipo_producto')->insert([
            ['id' => 202, 'letras_identificacion' => 'PRODUCTO_K', 'nombre' => 'Caza', 'padre_id' => null, 'categoria_id' => 3],
            ['id' => 203, 'letras_identificacion' => 'PRODUCTO_KVIP', 'nombre' => 'Caza VIP', 'padre_id' => 202, 'categoria_id' => 3],
            ['id' => 236, 'letras_identificacion' => 'ANEXOS_AP', 'nombre' => 'Anexo perros', 'padre_id' => null, 'categoria_id' => 3],
        ]);
    }

    /**
     * Pólizas de prueba del socio 1 (DNI 11111111H) en producto_k:
     * 10 enlazada en socios_productos con letras de subproducto, 11 solo con su socio_id,
     * 12 solo con su DNI (escrito con guion y minúscula), 13 de otro socio.
     */
    private function crearPolizas(): void
    {
        DB::table('producto_k')->insert([
            ['id' => 10, 'codigo_producto' => 'ENLAZADA', 'dni' => '11111111H', 'socio_id' => null, 'fecha_de_inicio' => '2026-01-01'],
            ['id' => 11, 'codigo_producto' => 'SOCIO_ID', 'dni' => '11111111H', 'socio_id' => 1, 'fecha_de_inicio' => '2026-02-01'],
            ['id' => 12, 'codigo_producto' => 'SOLO_DNI', 'dni' => '11111111-h', 'socio_id' => null, 'fecha_de_inicio' => '2026-03-01'],
            ['id' => 13, 'codigo_producto' => 'AJENA', 'dni' => '22222222J', 'socio_id' => 2, 'fecha_de_inicio' => '2026-04-01'],
        ]);
        DB::table('socios_productos')->insert(['id_socio' => 1, 'id_producto' => 10, 'letras_identificacion' => 'PRODUCTO_KVIP']);
    }

    private function ids($respuesta): array
    {
        $ids = array_map(fn ($p) => (int) $p['id'], $respuesta->getData(true));
        sort($ids);
        return $ids;
    }

    private function comoSocio(int $id): SocioController
    {
        // En una petición real lo hace el middleware auth:sanctum (shouldUse); aquí se llama al controlador directamente
        Sanctum::actingAs(Socio::find($id));
        return app(SocioController::class);
    }

    private function esperar403(callable $llamada): void
    {
        try {
            $llamada();
            $this->fail('Debería haber devuelto 403');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_cada_poliza_conserva_el_nombre_de_su_asegurado(): void
    {
        DB::table('socios')->where('id', 1)->update(['apellido_1' => 'García', 'apellido_2' => 'Gil']);
        DB::table('producto_k')->insert([
            ['id' => 20, 'dni' => '33333333P', 'socio_id' => 1, 'nombre_socio' => 'Ana', 'apellido_1' => 'López', 'apellido_2' => null],
            ['id' => 21, 'dni' => '11111111H', 'socio_id' => 1, 'nombre_socio' => null, 'apellido_1' => null, 'apellido_2' => null],
        ]);

        $polizas = collect($this->comoSocio(1)->getProductosBySocio(1, 202)->getData(true))->keyBy('id');
        $nombre = fn (int $id) => [$polizas[$id]['nombre_socio'], $polizas[$id]['apellido_1'], $polizas[$id]['apellido_2']];

        $this->assertSame(['Ana', 'López', null], $nombre(20), 'la póliza de un familiar lleva su nombre, no el del comprador');
        $this->assertSame(['Yo', 'García', 'Gil'], $nombre(21), 'una póliza sin nombre se rellena con el del socio');
    }

    public function test_un_socio_no_puede_listar_ni_buscar_socios(): void
    {
        $c = $this->comoSocio(1);
        $this->esperar403(fn () => $c->index());
        $this->esperar403(fn () => $c->getSociosByComercial(1));
    }

    public function test_un_socio_no_puede_ver_ni_tocar_a_otro_socio(): void
    {
        $c = $this->comoSocio(1);
        $this->esperar403(fn () => $c->show(2));
        $this->esperar403(fn () => $c->destroy(2));
        $this->assertSame(404, $c->getAsegurado('22222222J', 3)->getStatusCode(), 'otro DNI: 404, sin revelar que existe');
        $this->esperar403(fn () => $c->getPolizasBySocio(2, app(\App\Services\Payments\ProductoTableResolver::class)));
    }

    public function test_un_socio_si_puede_encontrarse_a_si_mismo_y_ver_sus_polizas(): void
    {
        $c = $this->comoSocio(1);
        $this->assertSame(200, $c->getAsegurado('11111111H', 3)->getStatusCode());
        $this->assertSame([], $c->getPolizasBySocio(1, app(\App\Services\Payments\ProductoTableResolver::class))->getData(true));
    }

    public function test_el_socio_ve_sus_polizas_aunque_no_esten_enlazadas_pero_no_por_dni(): void
    {
        $this->crearPolizas();
        $c = $this->comoSocio(1);
        $resolver = app(\App\Services\Payments\ProductoTableResolver::class);
        $this->assertSame([10, 11], $this->ids($c->getPolizasBySocio(1, $resolver)), 'ficha: enlazada + socio_id');
        $this->assertSame([10, 11], $this->ids($c->getProductosBySocio(1, 202)), 'Mis productos: enlazada + socio_id');
    }

    public function test_el_socio_ve_las_polizas_que_contrato_para_un_familiar_pero_no_las_de_otro_socio(): void
    {
        $this->crearPolizas();
        DB::table('producto_k')->insert([
            // Contratada por el socio 1 para otra persona: lleva el DNI del familiar y no está enlazada
            ['id' => 14, 'codigo_producto' => 'FAMILIAR', 'dni' => '33333333P', 'socio_id' => 1, 'fecha_de_inicio' => '2026-05-01'],
            // La misma persona asegurada por OTRO socio: no es del socio 1
            ['id' => 15, 'codigo_producto' => 'MISMO_FAMILIAR_DE_OTRO', 'dni' => '33333333P', 'socio_id' => 2, 'fecha_de_inicio' => '2026-06-01'],
        ]);
        $c = $this->comoSocio(1);
        $resolver = app(\App\Services\Payments\ProductoTableResolver::class);
        $this->assertSame([10, 11, 14], $this->ids($c->getProductosBySocio(1, 202)), 'Mis productos incluye al familiar');
        $this->assertSame([10, 11, 14], $this->ids($c->getPolizasBySocio(1, $resolver)));
        $this->assertSame([13, 15], $this->ids($this->comoSocio(2)->getProductosBySocio(2, 202)), 'el otro socio solo ve lo suyo');
    }

    public function test_el_socio_puede_abrir_la_poliza_de_su_familiar_pero_no_la_de_otro_socio(): void
    {
        $this->crearPolizas();
        DB::table('producto_k')->insert([
            ['id' => 14, 'codigo_producto' => 'FAMILIAR', 'dni' => '33333333P', 'socio_id' => 1, 'fecha_de_inicio' => '2026-05-01'],
            ['id' => 15, 'codigo_producto' => 'MISMO_FAMILIAR_DE_OTRO', 'dni' => '33333333P', 'socio_id' => 2, 'fecha_de_inicio' => '2026-06-01'],
        ]);
        Sanctum::actingAs(Socio::find(1));
        $productos = app(\App\Http\Controllers\ProductoController::class);

        $this->assertSame(200, $productos->show('PRODUCTO_K', 14)->getStatusCode(), 'la de su familiar sí');
        $this->assertSame(403, $productos->show('PRODUCTO_K', 15)->getStatusCode(), 'la misma persona asegurada por otro socio no');
        $this->assertSame(403, $productos->show('PRODUCTO_K', 13)->getStatusCode(), 'la de otro socio no');
    }

    public function test_el_comercial_ve_tambien_las_polizas_con_el_dni_del_socio(): void
    {
        $this->crearPolizas();
        Sanctum::actingAs(new Comercial(['id' => 5]));
        $c = app(SocioController::class);
        $resolver = app(\App\Services\Payments\ProductoTableResolver::class);
        $this->assertSame([10, 11, 12], $this->ids($c->getPolizasBySocio(1, $resolver)));
        $this->assertSame([10, 11, 12], $this->ids($c->getProductosBySocio(1, 202)));
        $this->assertSame([13], $this->ids($c->getPolizasBySocio(2, $resolver)));
    }

    public function test_un_socio_no_puede_cambiar_su_dni_pero_si_reenviarlo_igual(): void
    {
        $c = $this->comoSocio(1);
        $cambio = \Illuminate\Http\Request::create('/api/socio/1', 'PUT', ['dni' => '99999999R', 'nombre_socio' => 'Yo']);
        $this->assertSame(422, $c->update($cambio, 1)->getStatusCode());
        $igual = \Illuminate\Http\Request::create('/api/socio/1', 'PUT', ['dni' => '11111111-h', 'nombre_socio' => 'Nuevo']);
        $this->assertSame(200, $c->update($igual, 1)->getStatusCode());
        $this->assertSame('11111111H', DB::table('socios')->where('id', 1)->value('dni'));
        $this->assertSame('Nuevo', DB::table('socios')->where('id', 1)->value('nombre_socio'));
    }

    public function test_un_socio_no_puede_usar_el_listado_de_polizas_del_comercial(): void
    {
        Sanctum::actingAs(Socio::find(1));
        $p = app(\App\Http\Controllers\ProductoController::class);
        $this->assertSame(403, $p->getProductosByTipoAndSociedades('producto_k', \Illuminate\Http\Request::create('/'))->getStatusCode());
        $this->assertSame(403, $p->getProductosByTipoAndComercial('producto_k', 5, \Illuminate\Http\Request::create('/'))->getStatusCode());
    }

    public function test_un_comercial_sigue_pudiendo_listar_socios(): void
    {
        Sanctum::actingAs(new Comercial(['id' => 5]));
        $this->assertSame(200, app(SocioController::class)->index()->getStatusCode());
    }
}
