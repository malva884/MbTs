<?php

namespace App\Services;

use App\Models\DipPendingApproval;
use App\Models\HrApproverRequest;
use App\Models\HrHoursRequested;
use App\Models\HrHoursRequestedDetail;
use App\Models\HrRequestPending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Logica condivisa per riallineare/ricostruire gli approvatori di una
 * richiesta ferie ancora aperta (stato NULL).
 *
 * Usata da:
 * - app:hr-riallinea-approvatori (schedulato, centro cambiato nel legacy)
 * - endpoint manuale "Ripristina approvatori" (restart completo dell'iter)
 *
 * Nota sui livelli futuri: il Job RichiesteGiorniDipendenti li risolve
 * dinamicamente leggendo hr_approver_requests sul centro_di_costo della
 * richiesta, quindi qui basta aggiornare il centro e ricreare i pending
 * del livello corrente.
 */
class HrRequestRealignService
{
    /**
     * @return array{status:string, message:string, livello?:int, approvatori?:array}
     */
    public function realign(HrHoursRequested $richiesta, array $opts = []): array
    {
        $force = (bool) ($opts['force'] ?? false);
        $dryRun = (bool) ($opts['dry_run'] ?? false);
        $prefix = $opts['log_prefix'] ?? 'HR Riallinea';

        if (!is_null($richiesta->stato)) {
            return ['status' => 'error', 'message' => "La richiesta {$richiesta->id} e' gia' chiusa (stato={$richiesta->stato})."];
        }

        $dipendente = DB::connection('mysql_old')->table('employees')
            ->select('id', 'centro')
            ->where('matricola', $richiesta->dipendente_matricola)
            ->first();

        if (empty($dipendente)) {
            $msg = "{$prefix}: dipendente matricola {$richiesta->dipendente_matricola} non trovato nel DB legacy. Salto richiesta {$richiesta->id}.";
            Log::warning($msg);
            return ['status' => 'error', 'message' => $msg];
        }

        $nuovoCentro = trim((string) $dipendente->centro);
        $vecchioCentro = trim((string) $richiesta->centro_di_costo);

        if ($nuovoCentro === '') {
            return ['status' => 'error', 'message' => "Centro di costo vuoto nel DB legacy per matricola {$richiesta->dipendente_matricola}."];
        }

        if (!$force && strcasecmp($nuovoCentro, $vecchioCentro) === 0) {
            return ['status' => 'skipped', 'message' => "Centro di costo invariato ({$nuovoCentro})."];
        }

        Log::info("{$prefix}: richiesta {$richiesta->id} (bacheca {$richiesta->bacheca_id}) - centro: '{$vecchioCentro}' -> '{$nuovoCentro}'" . ($force ? ' (forzato)' : ''));

        // Pending attualmente aperti (stato NULL)
        $pendingsAperti = HrRequestPending::where('richiesta_id', $richiesta->id)
            ->whereNull('stato')
            ->get();

        if ($pendingsAperti->isEmpty() && !$force) {
            Log::info("{$prefix}: nessun pending aperto per richiesta {$richiesta->id}, aggiorno solo il centro.");
            if (!$dryRun) {
                $richiesta->centro_di_costo = $nuovoCentro;
                $richiesta->save();
            }
            return ['status' => 'updated', 'message' => 'Nessun pending aperto: aggiornato solo il centro di costo.'];
        }

        // Con force (ripristino manuale) una richiesta senza pending aperti
        // riparte comunque dal primo livello: il livello corrente e' solo
        // indicativo nel log.
        $livelloCorrente = $pendingsAperti->isEmpty()
            ? 0
            : (int) $pendingsAperti->min('livello');

        // Livelli configurati sul centro target
        $livelliNuovo = HrApproverRequest::where('centro_ci_costo', $nuovoCentro)
            ->where('disattivo', '=', 'false')
            ->pluck('livello')
            ->map(fn ($l) => (int) $l)
            ->unique()
            ->sort()
            ->values();

        if ($livelliNuovo->isEmpty()) {
            $msg = "{$prefix}: nessun approvatore attivo configurato per il centro '{$nuovoCentro}'. Richiesta {$richiesta->id} NON riallineata, intervento manuale richiesto.";
            Log::warning($msg);
            return ['status' => 'error', 'message' => "Nessun approvatore attivo configurato per il centro di costo '{$nuovoCentro}'."];
        }

        // Livello target nel nuovo centro:
        // - force (ripristino manuale): riparte dal primo livello
        // - altrimenti: stesso livello se esiste, altrimenti il primo
        //   livello oltre l'ultimo approvato, altrimenti il massimo
        if ($force) {
            $livelloTarget = (int) $livelliNuovo->first();
        } elseif ($livelliNuovo->contains($livelloCorrente)) {
            $livelloTarget = $livelloCorrente;
        } else {
            $ultimoApprovato = (int) (HrRequestPending::where('richiesta_id', $richiesta->id)
                ->where('stato', 1)
                ->max('livello') ?? 0);

            $livelloTarget = $livelliNuovo->first(fn ($l) => $l > $ultimoApprovato)
                ?? $livelliNuovo->last();
        }

        // Approvatori del centro target per il livello target
        $nuoviApprovatori = HrApproverRequest::select('users.email', 'users.full_name', 'users.id', 'hr_approver_requests.livello', 'hr_approver_requests.notifica')
            ->join('users', 'users.id', '=', 'hr_approver_requests.user_id')
            ->where('centro_ci_costo', $nuovoCentro)
            ->where('hr_approver_requests.livello', $livelloTarget)
            ->where('disattivo', '=', 'false')
            ->orderBy('users.full_name')
            ->get();

        if ($nuoviApprovatori->isEmpty()) {
            $msg = "{$prefix}: nessun utente attivo al livello {$livelloTarget} per il centro '{$nuovoCentro}'. Richiesta {$richiesta->id} NON riallineata.";
            Log::warning($msg);
            return ['status' => 'error', 'message' => "Nessun approvatore attivo al livello {$livelloTarget} per il centro '{$nuovoCentro}'."];
        }

        Log::info("{$prefix}: richiesta {$richiesta->id} - livello {$livelloCorrente} -> {$livelloTarget}, nuovi approvatori: " . $nuoviApprovatori->pluck('full_name')->implode(', '));

        if ($dryRun) {
            return [
                'status' => 'dry-run',
                'message' => "Livello {$livelloCorrente} -> {$livelloTarget}, approvatori: " . $nuoviApprovatori->pluck('full_name')->implode(', '),
                'livello' => $livelloTarget,
                'approvatori' => $nuoviApprovatori->pluck('full_name')->all(),
            ];
        }

        $users = [];
        $approvatori = [];
        $approvatoriId = [];

        DB::beginTransaction();
        try {
            // Aggiorna il centro sulla richiesta: i livelli futuri del Job
            // useranno automaticamente la nuova configurazione.
            $richiesta->centro_di_costo = $nuovoCentro;
            $richiesta->save();

            // Ricontrolla a tempo di query quali pending sono ancora aperti:
            // evita di cancellare un pending approvato in concorrenza
            // (race con il Job di approvazione).
            $pendingIdsAncoraAperti = HrRequestPending::where('richiesta_id', $richiesta->id)
                ->whereNull('stato')
                ->pluck('id');

            $deciseNelFrattempo = $pendingsAperti->pluck('id')->diff($pendingIdsAncoraAperti);
            if ($deciseNelFrattempo->isNotEmpty()) {
                Log::warning("{$prefix}: pending {$deciseNelFrattempo->implode(',')} decisi durante il riallineamento della richiesta {$richiesta->id}, vengono preservati.");
            }

            $deciseRemoto = DipPendingApproval::whereIn('mbts_pending_id', $pendingIdsAncoraAperti)
                ->whereNotNull('esito')
                ->count();
            if ($deciseRemoto > 0) {
                Log::warning("{$prefix}: {$deciseRemoto} approvazioni remote gia' decise per richiesta {$richiesta->id} verranno invalidate.");
            }

            // Elimina i record Bacheca ancora indecisi e i pending locali
            // ancora aperti.
            DipPendingApproval::whereIn('mbts_pending_id', $pendingIdsAncoraAperti)
                ->whereNull('esito')
                ->delete();

            HrRequestPending::whereIn('id', $pendingIdsAncoraAperti)
                ->whereNull('stato')
                ->delete();

            // In ripristino forzato invalida anche i pending gia' decisi ai
            // livelli precedenti: l'iter riparte da capo.
            if ($force) {
                $pendingDecisi = HrRequestPending::where('richiesta_id', $richiesta->id)
                    ->whereNotNull('stato')
                    ->pluck('id');

                DipPendingApproval::whereIn('mbts_pending_id', $pendingDecisi)
                    ->delete();

                HrRequestPending::whereIn('id', $pendingDecisi)->delete();
            }

            // Ricrea i pending per i nuovi approvatori e pubblica su Bacheca
            $approvalService = app(DipendentiApprovalService::class);

            foreach ($nuoviApprovatori as $user) {
                $approval = new HrRequestPending();
                $approval->richiesta_id = $richiesta->id;
                $approval->user_id = $user->id;
                $approval->approvatore = $user->full_name;
                $approval->livello = $livelloTarget;
                $approval->save();

                $bachecaUrl = $approvalService->approvalUrl($approvalService->publish($approval));

                $approvatori[] = $user->full_name;
                $approvatoriId[] = $user->id;
                $users[] = [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'notifica' => $user->notifica,
                    'bacheca_url' => $bachecaUrl,
                ];
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("{$prefix}: errore su richiesta {$richiesta->id}: " . $e->getMessage());
            return ['status' => 'error', 'message' => 'Errore durante il riallineamento: ' . $e->getMessage()];
        }

        // Rigenera il token lato bacheca esterna: i vecchi token email muoiono.
        $tokenEmail = Str::random(5) . uniqid();
        $this->setApprovazioneEmail($richiesta->bacheca_id, $tokenEmail, implode('-', $approvatoriId), $prefix);

        // Notifica i nuovi approvatori (i vecchi non vengono avvisati,
        // i loro link/token non sono piu' validi).
        $info = [
            'tipologia' => $this->getTipologiaTesto($richiesta->tipologia),
            'dipendente' => $richiesta->dipendente_cognome . ' ' . $richiesta->dipendente_nome,
            'matricola' => $richiesta->dipendente_matricola,
            'colore' => '0b5394',
        ];

        $giorniStringa = HrHoursRequestedDetail::where('richiesta_id', $richiesta->id)
            ->orderBy('data')
            ->get()
            ->map(fn ($g) => (object) [
                'data' => (string) $g->data,
                'tipologia' => (int) $g->tipologia,
                'ora_inizio' => (string) $g->ora_inizio,
                'ora_fine' => (string) $g->ora_fine,
            ])
            ->all();

        $subject = 'Richiesta Riassegnata Da Approvare ' . strtotime(date('Y-m-d H:i:s'));

        foreach ($users as $user) {
            if ($user['notifica'] == true) {
                $tokenEmailTmp = $tokenEmail . '-' . $richiesta->bacheca_id . '-' . $user['user_id'];
                $this->email($richiesta->id, 'emails/email_richiesta_giorni_dipendente', $subject, $info, (string) $user['email'], $approvatori, $giorniStringa, $tokenEmailTmp, $user['bacheca_url'] ?? null, $prefix);
            }
        }

        return [
            'status' => 'ok',
            'message' => "Iter ricostruito al livello {$livelloTarget} con " . count($approvatori) . ' approvatori.',
            'livello' => $livelloTarget,
            'approvatori' => $approvatori,
        ];
    }

    public function getTipologiaTesto($tipologiaId): string
    {
        switch ((int) $tipologiaId) {
            case 1: return 'Ferie';
            case 2: return '104';
            case 5: return 'Permesso';
            case 101: return 'Annullamento Ferie';
            case 102: return 'Annullamento 104';
            case 105: return 'Annullamento Permesso';
            default: return 'Richiesta';
        }
    }

    /**
     * Aggiorna token + lista approvatori sull'API esterna della bacheca.
     */
    private function setApprovazioneEmail($bachecaId, $token, $approvatori, string $prefix)
    {
        if (empty($bachecaId)) {
            return;
        }

        $url = 'https://app.metallurgicabresciana.it/turni/mb/richieste/api/set_approvazione.php';
        try {
            Http::timeout(10)->get($url, [
                'tk' => $token,
                'id' => $bachecaId,
                'approvatori' => $approvatori,
            ]);
        } catch (\Exception $e) {
            Log::error("{$prefix}: errore set_approvazione per bacheca_id {$bachecaId}: " . $e->getMessage());
        }
    }

    private function email($id, $template, $oggetto, $info, $email, $approvatori, $giorni, $token = null, $bachecaUrl = null, string $prefix = 'HR Riallinea')
    {
        if (empty($email)) {
            return;
        }

        try {
            Mail::send($template, compact('id', 'approvatori', 'giorni', 'info', 'token', 'bachecaUrl'), function ($message) use ($email, $oggetto) {
                $message->to($email)->subject($oggetto);
            });
            Log::info("{$prefix}: email inviata a {$email} per richiesta {$id}");
        } catch (\Exception $e) {
            Log::error("{$prefix}: impossibile inviare email a {$email} per richiesta {$id}: " . $e->getMessage());
        }
    }
}
