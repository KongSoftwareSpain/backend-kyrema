<?php

namespace Tests\Feature\Concerns;

use App\Models\ReferenciaSecuencia;
use App\Services\TarifasProgramadasService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tablas mínimas del seguro de cazador (producto_k + anexos_ka) y sus tarifas, sobre SQLite en memoria.
 * La clase que lo use debe definir las constantes K, K1 y KA (ids de tipo_producto).
 */
trait TablasDeCazador
{
    protected function crearTablasDeCazador(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->fail('Estos tests solo pueden correr sobre SQLite en memoria (revisa phpunit.xml).');
        }

        Schema::create('tipo_producto', function (Blueprint $t) {
            $t->id();
            $t->string('letras_identificacion')->nullable();
            $t->string('nombre')->nullable();
            $t->unsignedBigInteger('padre_id')->nullable();
            $t->unsignedBigInteger('tipo_producto_asociado')->nullable();
            $t->boolean('renovable')->nullable();
            $t->softDeletes();
        });
        Schema::create('tarifas_producto', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tipo_producto_id');
            $t->unsignedBigInteger('id_sociedad');
            foreach (TarifasProgramadasService::PRECIOS as $c) {
                $t->decimal($c, 10, 2)->default(0);
            }
        });
        (require database_path('migrations/2026_12_14_000001_create_tarifas_programadas_table.php'))->up();

        Schema::create('campos', function (Blueprint $t) {
            $t->id();
            $t->string('tipo_producto_id')->nullable();
            $t->string('nombre')->nullable();
            $t->string('nombre_codigo')->nullable();
            $t->string('opciones')->nullable();
            $t->string('tipo_dato')->nullable();
        });

        $comunes = function (Blueprint $t) {
            $t->id();
            foreach (TarifasProgramadasService::PRECIOS as $c) {
                $t->decimal($c, 10, 2)->nullable();
            }
            foreach (['fecha_de_inicio', 'fecha_de_fin', 'fecha_de_emisión', 'hora_de_emisión', 'created_at', 'updated_at', 'blob_name'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('anulado')->default(0);
        };
        Schema::create('producto_k', function (Blueprint $t) use ($comunes) {
            $comunes($t);
            $t->decimal('precio_final', 10, 2)->nullable();
            foreach (['subproducto', 'sociedad_id', 'socio_id', 'telefono', 'codigo_producto', 'tipo_de_pago', 'hora_de_inicio', 'hora_de_fin', 'renovado', 'renovado_por_id', 'pago_id', 'dni'] as $c) {
                $t->string($c)->nullable();
            }
        });
        Schema::create('anexos_ka', function (Blueprint $t) use ($comunes) {
            $comunes($t);
            $t->unsignedBigInteger('producto_id');
            $t->boolean('pendiente_pago')->nullable();
            $t->integer('duracion')->nullable();
            for ($i = 1; $i <= 8; $i++) {
                $t->string('plantilla_path_' . $i)->nullable();
            }
        });
        Schema::create((new ReferenciaSecuencia())->getTable(), function (Blueprint $t) {
            $t->id();
            $t->string('letras_identificacion');
            $t->unsignedBigInteger('ultimo_producto');
            $t->timestamps();
        });

        DB::table('tipo_producto')->insert([
            ['id' => self::K, 'letras_identificacion' => 'PRODUCTO_K', 'nombre' => 'Caza', 'padre_id' => null, 'tipo_producto_asociado' => null],
            ['id' => self::K1, 'letras_identificacion' => 'PRODUCTO_K1', 'nombre' => 'K1', 'padre_id' => self::K, 'tipo_producto_asociado' => null],
            ['id' => self::KA, 'letras_identificacion' => 'ANEXOS_KA', 'nombre' => 'Acompañantes', 'padre_id' => null, 'tipo_producto_asociado' => self::K],
        ]);
    }
}
