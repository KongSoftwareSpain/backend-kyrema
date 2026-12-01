<?php

namespace App\Services\Payments;

use App\Models\Payments\Pago;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Qué hacer con lo que se guardó antes de ir a pagar con tarjeta, cuando el pago se resuelve.
 *
 * Hay dos casos:
 * - Alta nueva: la póliza (y sus anexos) se crean con pendiente_pago=1 antes de ir a Redsys.
 * - Póliza que ya existía (p. ej. se le añaden anexos): la póliza ya está activa y solo los
 *   anexos nuevos se guardan con pendiente_pago=1 (ver AnexosController::conectarAnexosConProducto).
 *
 * Si el cobro falla o se abandona, solo se quita lo que se creó para ese cobro. Antes se borraba
 * siempre la póliza entera con todos sus anexos, también cuando la póliza ya existía.
 */
class CompraPendienteService
{
    /** Margen para reconocer un alta en tablas sin pendiente_pago: la póliza se crea justo antes del pago. */
    private const MINUTOS_ALTA = 15;

    public function __construct(private ProductoTableResolver $productoTableResolver)
    {
    }

    /** Cobro confirmado: se activan la póliza y los anexos que esperaban este pago. */
    public function confirmar(Pago $pago): void
    {
        [$tabla, $anexoTablas] = $this->tablas($pago);
        if (!$tabla) {
            return;
        }

        if (Schema::hasColumn($tabla, 'pendiente_pago')) {
            DB::table($tabla)->where('id', $pago->producto_id)->update(['pendiente_pago' => false]);
        }
        foreach ($anexoTablas as $anexoTabla) {
            if (Schema::hasColumn($anexoTabla, 'pendiente_pago')) {
                DB::table($anexoTabla)->where('producto_id', $pago->producto_id)->update(['pendiente_pago' => false]);
            }
        }
    }

    /** Cobro rechazado o abandonado: se quita solo lo que se creó para este pago. */
    public function descartar(Pago $pago): void
    {
        [$tabla, $anexoTablas] = $this->tablas($pago);
        if (!$tabla) {
            return;
        }

        $producto = DB::table($tabla)->where('id', $pago->producto_id)->first();
        if (!$producto) {
            return;
        }

        if ($this->esAltaNueva($tabla, $producto, $pago)) {
            // La póliza se creó para este pago y nunca llegó a ser real: fuera con sus anexos.
            foreach ($anexoTablas as $anexoTabla) {
                DB::table($anexoTabla)->where('producto_id', $pago->producto_id)->delete();
            }
            DB::table($tabla)->where('id', $pago->producto_id)->delete();
            return;
        }

        // La póliza ya existía: se conserva, y solo se quitan los anexos añadidos con este pago.
        $quitados = 0;
        foreach ($anexoTablas as $anexoTabla) {
            if (Schema::hasColumn($anexoTabla, 'pendiente_pago')) {
                $quitados += DB::table($anexoTabla)
                    ->where('producto_id', $pago->producto_id)
                    ->where('pendiente_pago', true)
                    ->delete();
            }
        }

        if ($quitados > 0) {
            // El certificado de la póliza y los de sus anexos pueden haberse generado ya con los anexos
            // quitados dentro: se vacían para que se regeneren desde la BD en la siguiente descarga
            // (igual que AnexosController al borrar un anexo). '' y no null: la columna es NOT NULL.
            if (Schema::hasColumn($tabla, 'blob_name')) {
                DB::table($tabla)->where('id', $pago->producto_id)->update(['blob_name' => '']);
            }
            foreach ($anexoTablas as $anexoTabla) {
                if (Schema::hasColumn($anexoTabla, 'blob_name')) {
                    DB::table($anexoTabla)->where('producto_id', $pago->producto_id)->update(['blob_name' => '']);
                }
            }
        }

        Log::info('Pago con tarjeta no completado en una póliza existente: se conserva la póliza', [
            'pago_id' => $pago->id,
            'tabla' => $tabla,
            'producto_id' => $pago->producto_id,
            'anexos_quitados' => $quitados,
        ]);
    }

    private function esAltaNueva(string $tabla, object $producto, Pago $pago): bool
    {
        // Si la póliza ya tuvo otro pago antes que este, ya existía (p. ej. se compró y enseguida se le
        // añadió algo, o el aviso de Redsys de su compra se retrasó o falló y sigue marcada como pendiente):
        // nunca se borra una póliza que pudo pagarse.
        $pagoAnterior = Pago::where('producto_id', $pago->producto_id)->where('id', '<', $pago->id)
            ->pluck('letras_identificacion')
            ->contains(fn ($l) => $this->productoTableResolver->tableName((string) $l) === $tabla);
        if ($pagoAnterior) {
            return false;
        }

        if (Schema::hasColumn($tabla, 'pendiente_pago')) {
            return (bool) $producto->pendiente_pago;
        }

        // Tablas sin la marca (las creadas después desde el configurador, p. ej. producto_gt): en un alta
        // la póliza se crea justo antes de iniciar el pago; una póliza más antigua ya existía.
        if (empty($producto->created_at) || !$pago->created_at) {
            return false;
        }

        return Carbon::parse($producto->created_at)
            ->greaterThanOrEqualTo(Carbon::parse($pago->created_at)->subMinutes(self::MINUTOS_ALTA));
    }

    /** @return array{0: ?string, 1: string[]} tabla de la póliza y tablas de sus anexos que existen */
    private function tablas(Pago $pago): array
    {
        if (!$pago->producto_id || !$pago->letras_identificacion) {
            return [null, []];
        }

        $tabla = $this->productoTableResolver->tableName($pago->letras_identificacion);
        if (!$tabla || !Schema::hasTable($tabla)) {
            Log::warning('Pago con tarjeta: no se pudo resolver la tabla de producto', [
                'pago_id' => $pago->id,
                'letras_identificacion' => $pago->letras_identificacion,
            ]);
            return [null, []];
        }

        $anexoTablas = array_values(array_filter(
            $this->productoTableResolver->anexoTableNames($pago->letras_identificacion),
            fn ($t) => Schema::hasTable($t) && Schema::hasColumn($t, 'producto_id')
        ));

        return [$tabla, $anexoTablas];
    }
}
