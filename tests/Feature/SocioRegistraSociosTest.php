<?php

namespace Tests\Feature;

use App\Http\Controllers\SocioController;
use App\Models\Comercial;
use App\Models\Socio;
use App\Services\Payments\ProductoTableResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Un socio puede dar de alta a las personas que asegura (sus familiares) y solo ve y toca las que él ha
 * creado. Si el DNI ya existía, puede contratar pero no ve ni cambia lo que había guardado.
 * Corre SIEMPRE sobre SQLite en memoria (ver phpunit.xml).
 */
class SocioRegistraSociosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->fail('Estos tests solo pueden correr sobre SQLite en memoria (revisa phpunit.xml).');
        }
        Schema::create('socios', function (Blueprint $t) {
            $t->id();
            foreach (['dni', 'nombre_socio', 'apellido_1', 'apellido_2', 'email', 'telefono', 'fecha_de_nacimiento',
                'sexo', 'direccion', 'poblacion', 'provincia', 'codigo_postal', 'password', 'vinculado'] as $columna) {
                $t->string($columna)->nullable();
            }
            $t->unsignedBigInteger('categoria_id')->nullable();
            $t->timestamps();
        });
        Schema::create('socios_comerciales', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_socio');
            $t->unsignedBigInteger('id_comercial');
            $t->timestamps();
        });
        Schema::create('socios_productos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_socio');
            $t->unsignedBigInteger('id_producto');
            $t->string('letras_identificacion');
        });
        Schema::create('tipo_producto', function (Blueprint $t) {
            $t->id();
            $t->string('letras_identificacion')->nullable();
            $t->string('nombre')->nullable();
            $t->unsignedBigInteger('padre_id')->nullable();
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
        });
        (require database_path('migrations/2026_12_10_000001_create_socios_registrados_table.php'))->up();

        DB::table('socios')->insert([
            ['id' => 1, 'dni' => '11111111H', 'nombre_socio' => 'Yo', 'apellido_1' => 'García', 'email' => 'yo@ejemplo.com', 'categoria_id' => 3],
            ['id' => 2, 'dni' => '22222222J', 'nombre_socio' => 'Otro', 'apellido_1' => 'Ruiz', 'email' => 'otro@ejemplo.com', 'categoria_id' => 3],
        ]);
        DB::table('tipo_producto')->insert(['id' => 202, 'letras_identificacion' => 'PRODUCTO_K', 'nombre' => 'Caza']);
    }

    private function como(int $id): SocioController
    {
        Sanctum::actingAs(Socio::find($id));
        return app(SocioController::class);
    }

    private function alta(array $asegurado, bool $sendEmail = false): Request
    {
        return Request::create('/api/socio/categoria/3', 'POST', [
            'asegurado' => $asegurado + ['id_comercial' => '7', 'nombre_socio' => 'Ana', 'apellido_1' => 'López', 'fecha_de_nacimiento' => '2000-05-20'],
            'sendEmail' => $sendEmail,
        ]);
    }

    private function registrados(int $id): array
    {
        return $this->como($id)->getRegistrados($id)->getData(true);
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

    public function test_un_socio_da_de_alta_a_un_familiar_y_lo_ve_en_su_pestana(): void
    {
        $respuesta = $this->como(1)->store($this->alta(['dni' => '33333333P', 'email' => 'ana@ejemplo.com'], true), 3);

        $this->assertSame(201, $respuesta->getStatusCode());
        $this->assertFalse($respuesta->getData(true)['email_sent'], 'a un familiar no se le crea cuenta ni se le envía correo');
        $id = (int) $respuesta->getData(true)['id'];
        $this->assertSame(7, (int) DB::table('socios_comerciales')->where('id_socio', $id)->value('id_comercial'));
        $this->assertSame(['33333333P'], array_column($this->registrados(1), 'dni'));
        $this->assertSame([], $this->registrados(2), 'otro socio no lo ve');
    }

    public function test_si_el_dni_ya_existia_puede_contratar_pero_no_ve_ni_cambia_sus_datos(): void
    {
        $c = $this->como(1);
        $respuesta = $c->store($this->alta(['dni' => '22222222-j', 'nombre_socio' => 'Inventado']), 3);

        $this->assertSame(200, $respuesta->getStatusCode());
        $this->assertSame(['ya_existia' => true], $respuesta->getData(true), 'sin id ni datos');
        $this->assertSame(2, DB::table('socios')->count(), 'no duplica la ficha');
        $this->assertSame('Otro', DB::table('socios')->where('id', 2)->value('nombre_socio'));
        $this->assertSame([], $this->registrados(1));
        $this->assertSame(404, $this->como(1)->getAsegurado('22222222J', 3)->getStatusCode());
        $this->esperar403(fn () => $this->como(1)->update(Request::create('/', 'PUT', ['nombre_socio' => 'Cambiado']), 2));
        $this->esperar403(fn () => $this->como(1)->getPolizasBySocio(2, app(ProductoTableResolver::class)));
    }

    public function test_el_socio_ve_y_corrige_la_ficha_que_el_creo_pero_no_su_dni(): void
    {
        $id = (int) $this->como(1)->store($this->alta(['dni' => '33333333P']), 3)->getData(true)['id'];

        $this->assertSame(200, $this->como(1)->getAsegurado('33333333-p', 3)->getStatusCode(), 'la encuentra aunque escriba el DNI con guion');
        $cambio = Request::create('/', 'PUT', ['telefono' => '600000000', 'dni' => '33333333P', 'password' => 'x', 'categoria_id' => 9]);
        $this->assertSame(200, $this->como(1)->update($cambio, $id)->getStatusCode());
        $ficha = DB::table('socios')->where('id', $id)->first();
        $this->assertSame('600000000', $ficha->telefono);
        $this->assertNull($ficha->password);
        $this->assertSame(3, (int) $ficha->categoria_id);
        $this->assertSame(422, $this->como(1)->update(Request::create('/', 'PUT', ['dni' => '99999999R']), $id)->getStatusCode());
        $this->assertSame(404, $this->como(2)->getAsegurado('33333333P', 3)->getStatusCode(), 'otro socio no la encuentra');
        $this->esperar403(fn () => $this->como(2)->update(Request::create('/', 'PUT', ['nombre_socio' => 'Z']), $id));
    }

    public function test_si_la_persona_crea_su_propia_cuenta_deja_de_poder_verla_quien_la_registro(): void
    {
        $id = (int) $this->como(1)->store($this->alta(['dni' => '33333333P']), 3)->getData(true)['id'];
        DB::table('socios')->where('id', $id)->update(['password' => 'hash']);

        $this->assertSame([], $this->registrados(1));
        $this->assertSame(404, $this->como(1)->getAsegurado('33333333P', 3)->getStatusCode());
        $this->esperar403(fn () => $this->como(1)->update(Request::create('/', 'PUT', ['nombre_socio' => 'Z']), $id));
    }

    public function test_de_la_persona_registrada_solo_ve_las_polizas_que_el_contrato(): void
    {
        $id = (int) $this->como(1)->store($this->alta(['dni' => '33333333P']), 3)->getData(true)['id'];
        DB::table('producto_k')->insert([
            ['id' => 20, 'dni' => '33333333-p', 'socio_id' => 1],
            ['id' => 21, 'dni' => '33333333P', 'socio_id' => 2],
            ['id' => 22, 'dni' => '11111111H', 'socio_id' => 1],
            ['id' => 23, 'dni' => '33333333P', 'socio_id' => null],
        ]);
        DB::table('socios_productos')->insert(['id_socio' => $id, 'id_producto' => 23, 'letras_identificacion' => 'PRODUCTO_K']);

        $polizas = $this->como(1)->getPolizasBySocio($id, app(ProductoTableResolver::class))->getData(true);

        $this->assertSame([20], array_map(fn ($p) => (int) $p['id'], $polizas));
    }

    public function test_un_socio_sin_dni_que_guarda_sus_propios_datos_no_crea_una_ficha_duplicada(): void
    {
        DB::table('socios')->where('id', 1)->update(['dni' => null]);

        $respuesta = $this->como(1)->store($this->alta(['dni' => '44444444A', 'nombre_socio' => ' yo ', 'apellido_1' => 'GARCÍA']), 3);

        $this->assertSame(200, $respuesta->getStatusCode());
        $this->assertSame(1, (int) $respuesta->getData(true)['id']);
        $this->assertSame('44444444A', DB::table('socios')->where('id', 1)->value('dni'));
        $this->assertSame(2, DB::table('socios')->count());
    }

    /** Dos fichas con el mismo correo dejarían al titular sin poder entrar: se entra por correo. */
    public function test_no_guarda_en_la_ficha_un_correo_que_ya_es_de_otro_socio(): void
    {
        $id = (int) $this->como(1)->store($this->alta(['dni' => '33333333P', 'email' => 'yo@ejemplo.com']), 3)->getData(true)['id'];
        $correo = fn () => DB::table('socios')->where('id', $id)->value('email');
        $this->assertNull($correo());

        $this->como(1)->update(Request::create('/', 'PUT', ['email' => 'otro@ejemplo.com']), $id);
        $this->assertNull($correo());

        $this->como(1)->update(Request::create('/', 'PUT', ['email' => 'ana@ejemplo.com']), $id);
        $this->assertSame('ana@ejemplo.com', $correo());
    }

    public function test_el_comercial_sigue_sin_poder_duplicar_un_dni(): void
    {
        Sanctum::actingAs(new Comercial(['id' => 5]));

        $respuesta = app(SocioController::class)->store($this->alta(['dni' => '22222222-J']), 3);

        $this->assertSame(409, $respuesta->getStatusCode());
        $this->assertSame(2, DB::table('socios')->count());
    }

    public function test_un_socio_no_puede_pedir_las_fichas_de_otro(): void
    {
        $this->esperar403(fn () => $this->como(1)->getRegistrados(2));
    }
}
