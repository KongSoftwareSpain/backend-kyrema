<?php

namespace App\Http\Middleware;

use App\Services\TarifasProgramadasService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Pone en vigor los precios programados antes de atender la petición, para que nadie vea los antiguos. */
class AplicarTarifasProgramadas
{
    public function __construct(private TarifasProgramadasService $tarifas)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        try {
            $this->tarifas->aplicarPendientes();
        } catch (\Throwable $e) {
            // Nunca debe tumbar la petición
            Log::error('No se han podido aplicar las tarifas programadas', ['error' => $e->getMessage()]);
        }

        return $next($request);
    }
}
