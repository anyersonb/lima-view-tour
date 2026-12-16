<?php

namespace App\Console\Commands;

use App\Services\CulqiReconciliationService;
use Illuminate\Console\Command;

/** Busca en Culqi los cobros cuya respuesta se perdió y los resuelve (ver CulqiReconciliationService). */
class ReconcileCulqiPayments extends Command
{
    protected $signature = 'payments:reconcile-culqi';

    protected $description = 'Resuelve los cobros con tarjeta que quedaron "verificando" (respuesta de Culqi perdida).';

    public function handle(CulqiReconciliationService $service): int
    {
        $r = $service->reconcileAll();
        $this->info("Cobrados: {$r['charged']} · Sin cobro (liberados): {$r['no_charge']} · Siguen pendientes: {$r['pending']}");

        return self::SUCCESS;
    }
}
