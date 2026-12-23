<?php

namespace Tests\Feature;

use App\Models\Payments\Pago;
use App\Models\Payments\PaymentGatewayLink;
use App\Services\Payments\CompraPendienteService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Regresión del fallo "una tarjeta rechazada borra la póliza entera": al añadir anexos con tarjeta a
 * una póliza que ya existía, si el pago fallaba o se abandonaba se borraba la póliza con TODOS sus
 * anexos. Ahora solo se quita lo que se creó para ese pago.
 *
 * Corre SIEMPRE sobre SQLite en memoria (ver phpunit.xml); el .env apunta a la BD real.
 */
class CompraPendienteServiceTest extends TestCase
{
    private CompraPendienteService $servicio;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->fail('Estos tests solo pueden correr sobre SQLite en memoria (revisa phpunit.xml).');
        }

        Schema::create('tipo_producto', function (Blueprint $t) {
            $t->id();
            $t->string('nombre')->nullable();
            $t->string('letras_identificacion');
            $t->unsignedBigInteger('padre_id')->nullable();
            $t->unsignedBigInteger('tipo_producto_asociado')->nullable();
        });
        Schema::create('pagos', function (Blueprint $t) {
            $t->id();
            $t->string('referencia')->nullable();
            $t->string('tipo_pago')->nullable();
            $t->decimal('monto', 10, 2)->nullable();
            $t->integer('amount_cents')->nullable();
            $t->string('currency')->nullable();
            $t->dateTime('fecha')->nullable();
            $t->string('estado')->nullable();
            $t->string('letras_identificacion')->nullable();
            $t->unsignedBigInteger('producto_id')->nullable();
            $t->unsignedBigInteger('sociedad_id')->nullable();
            $t->string('auth_code')->nullable();
            $t->string('response_code')->nullable();
            $t->string('response_message')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });
        Schema::create('payment_gateway_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('pago_id');
            $t->string('gateway');
            $t->unsignedBigInteger('redsys_request_id')->nullable();
            $t->string('gateway_order_ref')->nullable();
            $t->string('gateway_status')->nullable();
            $t->text('gateway_payload')->nullable();
            $t->string('access_token')->nullable();
            $t->dateTime('token_expires_at')->nullable();
            $t->dateTime('token_used_at')->nullable();
            $t->string('return_url')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });
        // Póliza con marca pendiente_pago (como producto_k) y su tabla de anexos
        Schema::create('producto_k', function (Blueprint $t) {
            $t->id();
            $t->boolean('pendiente_pago')->default(false);
            $t->string('blob_name')->default('');
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('anexos_ka', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('producto_id');
            $t->boolean('pendiente_pago')->default(false);
            $t->string('blob_name')->default('');
        });
        // Póliza SIN la marca (como producto_gt, creada desde el configurador)
        Schema::create('producto_gt', function (Blueprint $t) {
            $t->id();
            $t->dateTime('created_at')->nullable();
        });

        DB::table('tipo_producto')->insert([
            ['id' => 1, 'nombre' => 'Cazador', 'letras_identificacion' => 'PRODUCTO_K', 'padre_id' => null, 'tipo_producto_asociado' => null],
            ['id' => 2, 'nombre' => 'K1', 'letras_identificacion' => 'PRODUCTO_K1', 'padre_id' => 1, 'tipo_producto_asociado' => null],
            ['id' => 3, 'nombre' => 'Acompañante', 'letras_identificacion' => 'ANEXOS_KA', 'padre_id' => null, 'tipo_producto_asociado' => 1],
            ['id' => 4, 'nombre' => 'Guías', 'letras_identificacion' => 'PRODUCTO_GT', 'padre_id' => null, 'tipo_producto_asociado' => null],
        ]);

        $this->servicio = app(CompraPendienteService::class);
    }

    private function pago(string $letras, int $productoId, string $creado = 'now'): Pago
    {
        $pago = Pago::create([
            'tipo_pago' => 'tarjeta',
            'monto' => 20,
            'amount_cents' => 2000,
            'estado' => Pago::STATUS_PENDING,
            'letras_identificacion' => $letras,
            'producto_id' => $productoId,
        ]);
        $pago->created_at = now()->parse($creado);
        $pago->save();

        return $pago;
    }

    public function test_alta_nueva_rechazada_borra_la_poliza_y_sus_anexos(): void
    {
        DB::table('producto_k')->insert(['id' => 10, 'pendiente_pago' => true, 'created_at' => now()]);
        DB::table('anexos_ka')->insert(['producto_id' => 10, 'pendiente_pago' => true]);

        $this->servicio->descartar($this->pago('PRODUCTO_K1', 10));

        $this->assertSame(0, DB::table('producto_k')->count());
        $this->assertSame(0, DB::table('anexos_ka')->count());
    }

    public function test_anexo_nuevo_rechazado_en_poliza_existente_conserva_la_poliza_y_los_anexos_viejos(): void
    {
        DB::table('producto_k')->insert(['id' => 20, 'pendiente_pago' => false, 'blob_name' => 'cert.pdf', 'created_at' => now()->subYear()]);
        DB::table('anexos_ka')->insert([
            ['id' => 1, 'producto_id' => 20, 'pendiente_pago' => false, 'blob_name' => 'a1.pdf'],
            ['id' => 2, 'producto_id' => 20, 'pendiente_pago' => true, 'blob_name' => ''],
        ]);

        $this->servicio->descartar($this->pago('PRODUCTO_K1', 20));

        $this->assertSame(1, DB::table('producto_k')->where('id', 20)->count(), 'la póliza no se borra');
        $this->assertSame([1], DB::table('anexos_ka')->pluck('id')->all(), 'solo se quita el anexo nuevo');
        // Los certificados podían incluir el anexo quitado: se vacían para regenerarlos
        $this->assertSame('', DB::table('producto_k')->where('id', 20)->value('blob_name'));
        $this->assertSame('', DB::table('anexos_ka')->where('id', 1)->value('blob_name'));
    }

    public function test_poliza_marcada_pendiente_con_un_pago_anterior_no_se_borra(): void
    {
        // Compra cuyo aviso de Redsys se retrasó o falló: la póliza sigue marcada como pendiente
        DB::table('producto_k')->insert(['id' => 25, 'pendiente_pago' => true, 'created_at' => now()]);
        DB::table('anexos_ka')->insert(['id' => 5, 'producto_id' => 25, 'pendiente_pago' => true]);
        $this->pago('PRODUCTO_K1', 25);

        // Un segundo cobro con tarjeta sobre la misma póliza se rechaza
        $this->servicio->descartar($this->pago('PRODUCTO_K1', 25));

        $this->assertSame(1, DB::table('producto_k')->where('id', 25)->count(), 'la póliza no se borra');
        $this->assertSame(0, DB::table('anexos_ka')->where('producto_id', 25)->count(), 'solo se quitan los anexos sin pagar');
    }

    public function test_pago_confirmado_activa_la_poliza_y_los_anexos(): void
    {
        DB::table('producto_k')->insert(['id' => 30, 'pendiente_pago' => true, 'created_at' => now()]);
        DB::table('anexos_ka')->insert(['producto_id' => 30, 'pendiente_pago' => true]);

        $this->servicio->confirmar($this->pago('PRODUCTO_K', 30));

        $this->assertSame(0, (int) DB::table('producto_k')->where('id', 30)->value('pendiente_pago'));
        $this->assertSame(0, (int) DB::table('anexos_ka')->where('producto_id', 30)->value('pendiente_pago'));
    }

    public function test_tabla_sin_marca_distingue_alta_de_poliza_existente_por_la_fecha(): void
    {
        DB::table('producto_gt')->insert([
            ['id' => 1, 'created_at' => now()->subMonth()], // ya existía: se edita y se paga la diferencia
            ['id' => 2, 'created_at' => now()],             // alta creada para este pago
        ]);

        $this->servicio->descartar($this->pago('PRODUCTO_GT', 1));
        $this->servicio->descartar($this->pago('PRODUCTO_GT', 2));

        $this->assertSame([1], DB::table('producto_gt')->pluck('id')->all());
    }

    public function test_tabla_sin_marca_no_borra_una_poliza_recien_comprada_y_ya_pagada(): void
    {
        DB::table('producto_gt')->insert(['id' => 3, 'created_at' => now()]);
        $compra = $this->pago('PRODUCTO_GT', 3);
        $compra->update(['estado' => Pago::STATUS_PAID]);

        $this->servicio->descartar($this->pago('PRODUCTO_GT', 3)); // segundo pago, rechazado

        $this->assertSame(1, DB::table('producto_gt')->where('id', 3)->count());
    }

    public function test_el_comando_de_pagos_caducados_conserva_la_poliza_existente(): void
    {
        DB::table('producto_k')->insert(['id' => 40, 'pendiente_pago' => false, 'created_at' => now()->subYear()]);
        DB::table('anexos_ka')->insert([
            ['id' => 5, 'producto_id' => 40, 'pendiente_pago' => false],
            ['id' => 6, 'producto_id' => 40, 'pendiente_pago' => true],
        ]);
        $pago = $this->pago('PRODUCTO_K1', 40);
        PaymentGatewayLink::create([
            'pago_id' => $pago->id,
            'gateway' => 'redsys',
            'gateway_order_ref' => 'ORD000000040',
            'gateway_status' => 'created',
            'access_token' => 'token-caducado',
            // Días y no horas: el modelo guarda 'Y-m-d\TH:i:s' y SQLite compara texto con la 'T'.
            'token_expires_at' => now()->subDays(2),
        ]);

        Artisan::call('redsys:limpiar-pendientes');

        $this->assertSame(1, DB::table('producto_k')->where('id', 40)->count());
        $this->assertSame([5], DB::table('anexos_ka')->pluck('id')->all());
        $this->assertSame(Pago::STATUS_FAILED, $pago->fresh()->estado);
    }

    private function conFormaDePago(): void
    {
        Schema::table('producto_k', fn (Blueprint $t) => $t->string('tipo_de_pago')->nullable());
    }

    public function test_alta_con_tarjeta_sin_cobrar_pasada_una_hora_se_borra(): void
    {
        $this->conFormaDePago();
        DB::table('producto_k')->insert(['id' => 30, 'pendiente_pago' => true, 'tipo_de_pago' => 'Tarjeta', 'created_at' => now()->subMinutes(90)]);
        DB::table('anexos_ka')->insert(['producto_id' => 30, 'pendiente_pago' => true]);
        $pago = $this->pago('PRODUCTO_K1', 30, '-90 minutes');

        $this->assertSame(1, $this->servicio->descartarAltasSinCobrar());

        $this->assertSame(0, DB::table('producto_k')->where('id', 30)->count());
        $this->assertSame(0, DB::table('anexos_ka')->where('producto_id', 30)->count());
        $this->assertSame(Pago::STATUS_FAILED, $pago->fresh()->estado);
    }

    public function test_alta_con_tarjeta_reciente_no_se_toca(): void
    {
        $this->conFormaDePago();
        DB::table('producto_k')->insert(['id' => 31, 'pendiente_pago' => true, 'tipo_de_pago' => 'Tarjeta', 'created_at' => now()->subMinutes(10)]);
        $pago = $this->pago('PRODUCTO_K', 31, '-10 minutes');

        $this->assertSame(0, $this->servicio->descartarAltasSinCobrar());
        $this->assertSame(1, DB::table('producto_k')->where('id', 31)->count());
        $this->assertSame(Pago::STATUS_PENDING, $pago->fresh()->estado);
    }

    public function test_poliza_cambiada_a_mano_a_otra_forma_de_pago_no_se_borra(): void
    {
        $this->conFormaDePago();
        DB::table('producto_k')->insert(['id' => 32, 'pendiente_pago' => true, 'tipo_de_pago' => 'Transferencia', 'created_at' => now()->subMinutes(90)]);
        $pago = $this->pago('PRODUCTO_K', 32, '-90 minutes');

        $this->assertSame(0, $this->servicio->descartarAltasSinCobrar());
        $this->assertSame(1, DB::table('producto_k')->where('id', 32)->count());
        $this->assertSame(Pago::STATUS_PENDING, $pago->fresh()->estado);
    }

    public function test_poliza_ya_activa_o_tabla_sin_marca_no_se_borra(): void
    {
        $this->conFormaDePago();
        DB::table('producto_k')->insert(['id' => 33, 'pendiente_pago' => false, 'tipo_de_pago' => 'Tarjeta', 'created_at' => now()->subMinutes(90)]);
        DB::table('producto_gt')->insert(['id' => 34, 'created_at' => now()->subMinutes(90)]);
        $this->pago('PRODUCTO_K', 33, '-90 minutes');
        $this->pago('PRODUCTO_GT', 34, '-90 minutes');

        $this->assertSame(0, $this->servicio->descartarAltasSinCobrar());
        $this->assertSame(1, DB::table('producto_k')->where('id', 33)->count());
        $this->assertSame(1, DB::table('producto_gt')->where('id', 34)->count());
    }
}
