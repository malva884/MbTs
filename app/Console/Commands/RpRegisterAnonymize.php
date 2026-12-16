<?php

namespace App\Console\Commands;

use App\Models\RpRegisterLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RpRegisterAnonymize extends Command
{
    protected $signature = 'app:rp-register-anonymize
                            {--months=6 : Mesi dall\'ultima visita dopo i quali oscurare i dati}
                            {--dry-run : Mostra quanti record verrebbero oscurati senza modificare il DB}';

    protected $description = 'Oscura i dati sensibili dei visitatori reception dopo N mesi dall\'ultima visita (GDPR). L\'email viene cifrata e indicizzata con HMAC per la riattivazione al ritorno.';

    public function handle(): int
    {
        if (empty(config('app.visitor_hash_pepper'))) {
            $this->error('VISITOR_HASH_PEPPER non configurato nel .env: senza pepper il blind index non e\' utilizzabile.');

            return self::FAILURE;
        }

        $months = (int) $this->option('months');
        $threshold = now()->subMonths($months);
        $dryRun = (bool) $this->option('dry-run');

        // backfill del blind index sulle righe ancora attive che ne sono prive
        $backfilled = 0;

        DB::table('rp_register_logs')
            ->whereNull('email_hash')
            ->whereNull('anonimizzato_at')
            ->whereNotNull('email')
            ->where('email', '<>', RpRegisterLog::ANON_PLACEHOLDER)
            ->orderBy('id')
            ->chunkById(500, function ($rows) use (&$backfilled, $dryRun) {
                foreach ($rows as $row) {
                    $normalized = RpRegisterLog::normalizeEmail($row->email);
                    if ($normalized === null) {
                        continue;
                    }
                    if (! $dryRun) {
                        DB::table('rp_register_logs')
                            ->where('id', $row->id)
                            ->update(['email_hash' => RpRegisterLog::emailHash($normalized)]);
                    }
                    $backfilled++;
                }
            });

        $this->info("Blind index popolato su {$backfilled} righe.");

        // ultima visita = max(data_azione) delle attivita' del log;
        // se non ci sono attivita' si usa data_scadenza (fallback created_at)
        $logs = DB::table('rp_register_logs as l')
            ->leftJoinSub(
                DB::table('rp_register_activities')
                    ->select('rp_register_id', DB::raw('MAX(data_azione) as last_visit'))
                    ->groupBy('rp_register_id'),
                'a',
                'a.rp_register_id',
                '=',
                'l.id'
            )
            ->whereNull('l.anonimizzato_at')
            ->whereRaw('COALESCE(a.last_visit, l.data_scadenza, l.created_at) < ?', [$threshold])
            ->select('l.id', 'l.email')
            ->get();

        $this->info("{$logs->count()} anagrafiche da oscurare (visita precedente al {$threshold->toDateString()}).");

        $scrubbed = 0;

        foreach ($logs as $row) {
            if ($dryRun) {
                $scrubbed++;
                continue;
            }


            DB::transaction(function () use ($row) {
                $placeholder = RpRegisterLog::ANON_PLACEHOLDER;
                $email = RpRegisterLog::normalizeEmail($row->email);

                DB::table('rp_register_logs')->where('id', $row->id)->update([
                    // conserva l'email cifrata per audit/recupero; il match al ritorno usa email_hash
                    'email_enc' => ($email !== null && $email !== $placeholder) ? Crypt::encryptString($email) : null,
                    'email' => $placeholder,
                    'nome' => $placeholder,
                    'azienda' => $placeholder,
                    'username_wifi' => $placeholder,
                    'password_wifi' => $placeholder,
                    'informativa' => 0,
                    'attivo' => 0,
                    'anonimizzato_at' => now(),
                ]);

                DB::table('registro_account_wifis')->where('register_id', $row->id)->update([
                    'nome' => $placeholder,
                    'azienda' => $placeholder,
                    'username' => $placeholder,
                    'email' => $placeholder,
                    'password' => $placeholder,
                ]);
            });

            $scrubbed++;

        }

        $this->info(($dryRun ? '[DRY-RUN] Verrebbero oscurate ' : 'Oscurate ')."{$scrubbed} anagrafiche.");

        return self::SUCCESS;
    }
}
