<?php

namespace App\Services;

use Carbon\Carbon;

/**
 * Bloqueo temporal pedido por Canama (14-15/12/2026): hasta el 31/12/2026 no se pueden dar de alta
 * seguros de cazador ni anexos suyos con fecha de inicio posterior al 31 de diciembre.
 *
 * Se desbloquea solo a las 00:00 del 1 de enero (manda la fecha de hoy, no hay nada que tocar).
 * Vale para todos los usuarios, también el administrador. Una vez pasada la fecha este servicio no hace
 * nada y se puede borrar junto con sus llamadas.
 */
class BloqueoInicioCazadorService
{
    /** Último día en que puede empezar un seguro de cazador o un anexo suyo mientras dure el bloqueo. */
    public const ULTIMO_INICIO_PERMITIDO = '2026-12-31';

    private const TABLA_CAZADOR = 'producto_k';

    public function activo(): bool
    {
        return Carbon::today()->toDateString() <= self::ULTIMO_INICIO_PERMITIDO;
    }

    /** ¿El bloqueo está activo y esta tabla (el seguro de cazador o el padre de un anexo) entra en él? */
    public function aplicaA(?string $tablaProducto): bool
    {
        return $this->activo() && strtolower((string) $tablaProducto) === self::TABLA_CAZADOR;
    }

    /**
     * @param  string|null  $tablaProducto  tabla del seguro (en un anexo, la de su seguro padre)
     * @param  mixed        $inicio         fecha de inicio que se quiere guardar
     * @throws \DomainException  mensaje apto para mostrarse al usuario
     */
    public function comprobar(?string $tablaProducto, $inicio, string $queEs = 'seguros de cazador'): void
    {
        if (empty($inicio) || !$this->aplicaA($tablaProducto)) {
            return;
        }

        if ($this->esPosterior($inicio)) {
            throw new \DomainException($this->mensaje($queEs));
        }
    }

    public function esPosterior($inicio): bool
    {
        return Carbon::parse($inicio)->toDateString() > self::ULTIMO_INICIO_PERMITIDO;
    }

    public function mensaje(string $queEs = 'seguros de cazador'): string
    {
        return "Por ahora no se pueden dar de alta {$queEs} con fecha de inicio posterior al 31 de diciembre de 2026. "
            . 'Elige una fecha de inicio igual o anterior; desde el 1 de enero se podrá.';
    }
}
