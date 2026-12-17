<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Precios que todavía no están en vigor (ver TarifasProgramadasService). */
    public function up(): void
    {
        if (Schema::hasTable('tarifas_programadas')) {
            return;
        }

        Schema::create('tarifas_programadas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tipo_producto_id');
            $table->unsignedBigInteger('id_sociedad');
            $table->decimal('precio_base', 10, 2);
            $table->decimal('extra_1', 10, 2)->default(0);
            $table->decimal('extra_2', 10, 2)->default(0);
            $table->decimal('extra_3', 10, 2)->default(0);
            $table->decimal('precio_total', 10, 2);
            $table->date('vigente_desde');
            $table->dateTime('aplicada_at')->nullable();
            $table->unique(['tipo_producto_id', 'id_sociedad', 'vigente_desde'], 'tarifas_programadas_unica');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tarifas_programadas');
    }
};
