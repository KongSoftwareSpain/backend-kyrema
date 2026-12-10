<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Qué personas (socios sin cuenta) ha dado de alta cada socio: es lo que ve en su pestaña "Socios". */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('socios_registrados', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_socio');
            $table->unsignedBigInteger('id_socio_registrado');
            $table->timestamps();
            $table->unique(['id_socio', 'id_socio_registrado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('socios_registrados');
    }
};
