<?php

namespace App\Console\Commands;

use App\Models\HrHoursRequested;
use App\Services\HrRequestRealignService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Riallinea gli approvatori delle richieste ancora in attesa (stato NULL)
 * quando il dipendente ha cambiato centro di costo nel DB legacy
 * (mysql_old.employees.centro).
 *
 * I livelli futuri vengono gia' risolti dinamicamente dal Job
 * RichiesteGiorniDipendenti leggendo hr_approver_requests sul nuovo
 * centro: qui aggiorniamo centro_di_costo e ricostruiamo i pending
 * ancora aperti (stato NULL) del livello corrente, che altrimenti
 * resterebbero assegnati ai vecchi approvatori.
 */
class HrRiallineaApprovatori extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:hr-riallinea-approvatori
                            {--richiesta= : ID di una singola richiesta da riallineare}
                            {--dry-run : Solo log, nessuna modifica a DB/API/email}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Riallinea gli approvatori delle richieste aperte quando il dipendente cambia centro di costo';

    /**
     * Execute the console command.
     */
    public function handle(HrRequestRealignService $realignService)
    {
        ini_set('max_execution_time', -1);
        $dryRun = (bool) $this->option('dry-run');

        Log::info('=== INIZIO COMANDO: app:hr-riallinea-approvatori' . ($dryRun ? ' (DRY-RUN)' : '') . ' ===');

        $query = HrHoursRequested::whereNull('stato');

        if ($richiestaId = $this->option('richiesta')) {
            $query->where('id', $richiestaId);
        }

        $richieste = $query->get();
        Log::info("HR Riallinea: trovate {$richieste->count()} richieste aperte da verificare.");

        $riallineate = 0;

        foreach ($richieste as $richiesta) {
            try {
                $result = $realignService->realign($richiesta, [
                    'dry_run' => $dryRun,
                    'log_prefix' => 'HR Riallinea',
                ]);

                if (in_array($result['status'], ['ok', 'updated', 'dry-run'], true)) {
                    $riallineate++;
                }
            } catch (\Throwable $e) {
                Log::error("HR Riallinea: errore su richiesta {$richiesta->id}: " . $e->getMessage());
            }
        }

        Log::info("HR Riallinea: {$riallineate} richieste riallineate.");
        Log::info('=== FINE COMANDO: app:hr-riallinea-approvatori ===');

        return Command::SUCCESS;
    }
}
