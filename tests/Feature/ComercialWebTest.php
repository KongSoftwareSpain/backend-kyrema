<?php

namespace Tests\Feature;

use App\Models\Comercial;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Comercial «Web»: emisor de los seguros que contrata el socio por su cuenta (Canama, 28/12/2026).
 * Corre SIEMPRE sobre SQLite en memoria (ver phpunit.xml); el .env apunta a la BD real.
 */
class ComercialWebTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->fail('Estos tests solo pueden correr sobre SQLite en memoria (revisa phpunit.xml).');
        }

        Schema::create('comercial', function (Blueprint $t) {
            $t->id();
            $t->string('nombre');
            $t->unsignedBigInteger('id_sociedad');
            $t->string('usuario');
            $t->string('email');
            $t->string('contraseña');
            $t->string('dni');
            $t->boolean('responsable')->default(false);
            $t->boolean('pagina_web')->default(false);
            $t->date('fecha_alta')->nullable();
        });
    }

    public function test_se_crea_la_primera_vez_y_despues_se_reutiliza(): void
    {
        $web = Comercial::webDeSociedad(10027);

        $this->assertSame('Web', $web->nombre);
        $this->assertEquals(10027, $web->id_sociedad);
        $this->assertEquals(1, $web->pagina_web);
        $this->assertEquals(0, $web->responsable);
        $this->assertSame('', $web->email);

        $otraVez = Comercial::webDeSociedad(10027);
        $this->assertEquals($web->id, $otraVez->id);
        $this->assertSame(1, DB::table('comercial')->where('id_sociedad', 10027)->count());
    }

    public function test_reutiliza_un_comercial_web_que_ya_existiera(): void
    {
        DB::table('comercial')->insert([
            'id' => 50, 'nombre' => ' web ', 'id_sociedad' => 10051, 'usuario' => 'web', 'email' => 'x@x.es',
            'contraseña' => 'x', 'dni' => '',
        ]);

        $this->assertEquals(50, Comercial::webDeSociedad(10051)->id);
        $this->assertSame(1, DB::table('comercial')->count());
    }

    public function test_cada_sociedad_tiene_el_suyo_y_nadie_conoce_su_contrasena(): void
    {
        $a = Comercial::webDeSociedad(1);
        $b = Comercial::webDeSociedad(2);

        $this->assertNotEquals($a->id, $b->id);
        $this->assertNotEquals($a->usuario, $b->usuario);
        $this->assertFalse(Hash::check('', DB::table('comercial')->where('id', $a->id)->value('contraseña')));
    }
}
