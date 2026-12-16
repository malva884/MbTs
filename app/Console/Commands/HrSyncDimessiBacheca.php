<?php

namespace App\Console\Commands;

use App\Models\DipEmployee;
use App\Models\DipUser;
use App\Models\HrEmployee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class HrSyncDimessiBacheca extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hr:sync-dimessi-bacheca {--dry-run : Esegue senza apportare modifiche}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Allinea e disattiva gli account Bacheca (mysql_dipendenti) per tutti i dipendenti dimessi';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dryRun = $this->option('dry-run');

        $this->info($dryRun ? 'Avvio simulazione (dry-run)...' : 'Avvio sincronizzazione dimessi su Bacheca...');

        DB::connection('mysql_dipendenti')->reconnect();

        $dimessi = HrEmployee::where('dimesso', true)->get();
        $this->info("Trovati {$dimessi->count()} dipendenti dimessi in MbTs.");

        $disattivati = 0;
        $giaDisattivati = 0;
        $nonTrovati = 0;

        foreach ($dimessi as $employee) {
            $dipEmployee = DipEmployee::where('employee_id', $employee->matricola)->first();
            $dipUser = null;

            if ($dipEmployee && !empty($dipEmployee->user_id)) {
                $dipUser = DipUser::find($dipEmployee->user_id);
            }

            if (!$dipUser && $dipEmployee) {
                $dipUser = DipUser::where('employee_id', $dipEmployee->id)->first();
            }

            if (!$dipUser && !empty($employee->email)) {
                $dipUser = DipUser::where('email', trim($employee->email))->first();
            }

            if (!$dipUser && !$dipEmployee) {
                $nonTrovati++;
                continue;
            }

            $userNeedsUpdate = false;
            if ($dipUser) {
                $isAlreadyDisabled = empty($dipUser->role) && empty($dipUser->remember_token) && $dipUser->disabled;
                if (!$isAlreadyDisabled) {
                    $userNeedsUpdate = true;
                }
            }

            $employeeNeedsUpdate = false;
            if ($dipEmployee && (!$dipEmployee->deleted || !empty($dipEmployee->squadra_emergenze) || !empty($dipEmployee->emergency_team_member_id))) {
                $employeeNeedsUpdate = true;
            }

            if (!$userNeedsUpdate && !$employeeNeedsUpdate) {
                $giaDisattivati++;
                continue;
            }

            if (!$dryRun) {
                if ($dipUser && $userNeedsUpdate) {
                    $dipUser->role = [];
                    $dipUser->password = Hash::make(Str::random(60));
                    $dipUser->remember_token = null;
                    $dipUser->disabled = true;
                    $dipUser->save();

                    DB::connection('mysql_dipendenti')
                        ->table('personal_access_tokens')
                        ->where('tokenable_id', $dipUser->id)
                        ->delete();
                }

                if ($dipEmployee && $employeeNeedsUpdate) {
                    $dipEmployee->squadra_emergenze = null;
                    $dipEmployee->emergency_team_member_id = null;
                    $dipEmployee->deleted = true;
                    $dipEmployee->save();
                }
            }

            $disattivati++;
            $this->line("Dipendente {$employee->matricola} ({$employee->nome_completo}): account disattivato.");
        }

        $this->info("Completato. Disattivati: {$disattivati}, Già disattivati: {$giaDisattivati}, Non trovati in Bacheca: {$nonTrovati}.");

        return Command::SUCCESS;
    }
}
