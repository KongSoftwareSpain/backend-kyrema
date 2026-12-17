<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Precios con fecha de entrada en vigor. Se cargan antes en `tarifas_programadas` y pasan solos a
 * `tarifas_producto` con la primera petición que llega a partir de ese día (no depende de ningún cron).
 *
 * Manda la fecha de contratación: lo contratado antes del cambio conserva su precio.
 */
class TarifasProgramadasService
{
    public const PRECIOS = ['precio_base', 'extra_1', 'extra_2', 'extra_3', 'precio_total'];

    /** Pasa a `tarifas_producto` los precios cuya fecha ya ha llegado. Devuelve cuántos ha aplicado. */
    public function aplicarPendientes(): int
    {
        $pendientes = DB::table('tarifas_programadas')
            ->whereNull('aplicada_at')
            ->where('vigente_desde', '<=', Carbon::today()->toDateString())
            ->orderBy('vigente_desde')
            ->get();

        if ($pendientes->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($pendientes) {
            $aplicadas = 0;

            foreach ($pendientes as $p) {
                $filas = DB::table('tarifas_producto')
                    ->where('tipo_producto_id', $p->tipo_producto_id)
                    ->where('id_sociedad', $p->id_sociedad)
                    ->update(array_intersect_key((array) $p, array_flip(self::PRECIOS)));

                if (!$filas) {
                    Log::warning('Tarifa programada sin tarifa que actualizar', ['id' => $p->id]);
                    continue;
                }

                DB::table('tarifas_programadas')->where('id', $p->id)
                    ->update(['aplicada_at' => Carbon::now()->format('Y-m-d\TH:i:s')]);
                $aplicadas++;
            }

            return $aplicadas;
        });
    }

    /** ¿Ha cambiado el precio de este producto después del día en que se contrató? */
    public function contratadoAntesDeUnCambio($tipoProductoId, $fechaContratacion): bool
    {
        if (!$fechaContratacion) {
            return false;
        }

        return $this->aplicadas($tipoProductoId)
            ->where('vigente_desde', '>', Carbon::parse($fechaContratacion)->toDateString())
            ->exists();
    }

    /** ¿Se le ha aplicado ya algún cambio de precio programado? */
    public function tienePreciosNuevos($tipoProductoId): bool
    {
        return $this->aplicadas($tipoProductoId)->exists();
    }

    private function aplicadas($tipoProductoId)
    {
        return DB::table('tarifas_programadas')
            ->where('tipo_producto_id', $tipoProductoId)
            ->whereNotNull('aplicada_at');
    }
}
