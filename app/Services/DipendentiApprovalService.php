<?php

namespace App\Services;

use App\Models\DipPendingApproval;
use App\Models\DipUser;
use App\Models\HrHoursRequested;
use App\Models\HrHoursRequestedDetail;
use App\Models\HrRequestPending;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pubblica le richieste ferie/permessi da approvare sulla Bacheca Dipendenti
 * (mysql_dipendenti.pending_approvals) cosi' che gli approvatori possano
 * decidere da remoto tramite la pagina pubblica /approva/{token}, dato che
 * MbTs non e' raggiungibile dall'esterno.
 */
class DipendentiApprovalService
{
    /**
     * Pubblica (idempotente) un record pending_approvals per il HrRequestPending.
     * Ritorna il record creato/esistente, oppure null se saltato o in errore.
     */
    public function publish(HrRequestPending $pending): ?DipPendingApproval
    {
        try {
            // Pending gia' decisa: niente da pubblicare
            if (!is_null($pending->stato)) {
                return null;
            }

            // Idempotenza: un solo record pubblico per pending
            $existing = DipPendingApproval::where('mbts_pending_id', $pending->id)->first();
            if ($existing) {
                return $existing;
            }

            $richiesta = HrHoursRequested::find($pending->richiesta_id);
            if (!$richiesta) {
                Log::warning("Bacheca Approvals: richiesta {$pending->richiesta_id} non trovata per pending {$pending->id}");
                return null;
            }

            $approverUser = User::find($pending->user_id);
            $approverEmail = !empty($approverUser->email) ? trim($approverUser->email) : null;

            // Collega l'utente Bacheca se riconoscibile via email
            $dipUser = null;
            if (!empty($approverEmail)) {
                $dipUser = DipUser::where('email', $approverEmail)->first();
            }

            $giorni = HrHoursRequestedDetail::where('richiesta_id', $richiesta->id)
                ->orderBy('data')
                ->get()
                ->map(fn ($g) => [
                    'data' => (string) $g->data,
                    'tipologia' => (int) $g->tipologia,
                    'ora_inizio' => $g->ora_inizio ? (string) $g->ora_inizio : null,
                    'ora_fine' => $g->ora_fine ? (string) $g->ora_fine : null,
                    'ore_richieste' => $g->ore_richieste ? (string) $g->ore_richieste : null,
                ])
                ->values()
                ->all();

            $pa = new DipPendingApproval();
            $pa->token = (string) Str::uuid();
            $pa->bacheca_id = $richiesta->bacheca_id;
            $pa->mbts_richiesta_id = $richiesta->id;
            $pa->mbts_pending_id = $pending->id;
            $pa->approver_mbts_user_id = $pending->user_id;
            $pa->approver_user_id = $dipUser?->id;
            $pa->approver_email = $approverEmail;
            $pa->dati = [
                'dipendente' => trim($richiesta->dipendente_cognome . ' ' . $richiesta->dipendente_nome),
                'matricola' => $richiesta->dipendente_matricola,
                'tipologia_id' => (int) $richiesta->tipologia,
                'tipologia' => $this->tipologiaTesto($richiesta->tipologia),
                'motivazione' => $richiesta->motivazione,
                'note' => $richiesta->note,
                'data_richiesta' => (string) $richiesta->data_richiesta,
                'centro_di_costo' => $richiesta->centro_di_costo,
                'livello' => (int) $pending->livello,
                'approvatore' => $pending->approvatore,
                'giorni' => $giorni,
            ];
            $pa->expires_at = null; // nessuna scadenza
            $pa->save();

            Log::info("Bacheca Approvals: pubblicata richiesta {$richiesta->id} per approvatore {$pending->user_id}");

            return $pa;
        } catch (\Exception $e) {
            Log::error("Bacheca Approvals: errore pubblicazione pending {$pending->id}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * URL pubblico della pagina di approvazione sulla Bacheca.
     * Null se BACHECA_URL non e' configurato.
     */
    public function approvalUrl(?DipPendingApproval $pa): ?string
    {
        $base = rtrim((string) config('services.bacheca.url'), '/');
        if (!$pa || empty($base)) {
            return null;
        }

        return $base . '/approva/' . $pa->token;
    }

    private function tipologiaTesto($tipologiaId): string
    {
        switch ((int) $tipologiaId) {
            case 1: return 'Ferie';
            case 2: return '104';
            case 3: return 'Malattia';
            case 4: return 'Assenza';
            case 5: return 'Permesso';
            case 101: return 'Annullamento Ferie';
            case 102: return 'Annullamento 104';
            case 105: return 'Annullamento Permesso';
            default: return 'Richiesta';
        }
    }
}
