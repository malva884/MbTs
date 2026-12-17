<?php

namespace App\Http\Controllers;

use App\Jobs\EmployeeDriver;
use App\Jobs\EmployeeSyncPortal;
use App\Jobs\HrCreazioneFormazioniAutomatiche;
use App\Jobs\RevokeEmployeeAccesses;
use App\Models\DipDepartment;
use App\Models\HrCostCenter;
use App\Models\HrDepartment;
use App\Models\HrEmployee;
use App\Models\HrEmployeeAccess;
use App\Models\HrEmployeeTrainingMandatory;
use App\Models\HrEmployeeTrainingProfessional;
use App\Models\HrHoursRequested;
use App\Models\HrHoursRequestedDetail;
use App\Models\HrTraining;
use App\Models\EmployeeShift;
use App\Models\DipEmployee;
use App\Models\DipUser;
use App\Services\GoogleDrive;
use App\Services\SettingService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class HrEmployeeController extends Controller
{
    public function list(Request $request)
    {
        $sortByName = $request->get('sortBy');
        $orderBy = $request->get('orderBy');
        $dipendenteBy = $request->get('dipendente');
        $matricolaBy = $request->get('matricola');
        $dimessoBy = $request->get('dimesso');
        $repartoBy = $request->get('reparto');
        $centroBy = $request->get('centro');

        if (empty($sortByName)) {
            $sortByName = 'nome_completo';
            $orderBy = 'asc';
        }
        $objs = DB::table('hr_employees')
            ->select('hr_employees.*','hr_departments.reparto')
            ->leftJoin('hr_departments','hr_employees.reparto_id','hr_departments.id')
            ->Where(function ($query) use ($dipendenteBy) {
                if ($dipendenteBy)
                    $query->Where('nome_completo', 'LIKE', '%' . $dipendenteBy . '%');
            })
            ->Where(function ($query) use ($matricolaBy) {
                if ($matricolaBy)
                    $query->Where('matricola', 'LIKE', '%' . $matricolaBy . '%');
            })
            ->Where(function ($query) use ($repartoBy) {
                if ($repartoBy)
                    $query->Where('reparto_id', $repartoBy);
            })
            ->Where(function ($query) use ($centroBy) {
                if ($centroBy)
                    $query->Where('centro_id', $centroBy);
            })
            ->orderBy($sortByName, $orderBy) //order in descending order
            ->paginate($request->itemsPerPage);

        return response()->json($objs);
    }

    public function import()
    {
        set_time_limit(60);

        try {
            $ems = DB::connection('mysql_old')->table('employees')
                ->select('employees.*', 'department_jobs.department')
                ->join('department_jobs', 'employees.department', 'department_jobs.id')
                ->get();

            $importedCount = 0;
            $skippedCount = 0;

            $parseDate = function ($v) {
                if (empty($v) || $v === '0000-00-00') {
                    return null;
                }
                try {
                    return Carbon::parse($v)->toDateString();
                } catch (\Throwable) {
                    return null;
                }
            };

            foreach ($ems as $em) {
                $matricola = trim((string)($em->matricola ?? ''));

                try {
                    Log::info('Import dipendente: ' . ($em->nome ?? '') . ' ' . ($em->cognome ?? '') . ' (matricola: ' . $matricola . ')');

                    if ($matricola === '') {
                        Log::warning('Import saltato, matricola mancante: ' . ($em->nome ?? '') . ' ' . ($em->cognome ?? ''));
                        $skippedCount++;
                        continue;
                    }

                    $o = HrEmployee::where('matricola', $matricola)->first();
                    if (empty($o->id)) {
                        $o = new HrEmployee();
                    }

                    $r = HrDepartment::where('reparto', $em->department)->first();
                    if (empty($r->id)) {
                        $r = new HrDepartment();
                        $r->Reparto = $em->department;
                        $r->save();
                    }

                    $c = HrCostCenter::where('valore', $em->centro)->first();
                    if (empty($c->id)) {
                        $c = new HrCostCenter();
                        $c->centro_di_costo = ucwords(str_replace("_", " ", $em->centro));
                        $c->valore = $em->centro;
                        $c->disattivo = false;
                        $c->save();
                    }

                    $nome = trim((string)($em->nome ?? '')) ?: 'N/D';
                    $cognome = trim((string)($em->cognome ?? '')) ?: 'N/D';

                    $o->nome = $nome;
                    $o->cognome = $cognome;
                    $o->nome_completo = $nome . ' ' . $cognome;
                    $o->matricola = $matricola;
                    $o->sesso = null;
                    $o->email = $em->email;
                    $o->data_assunzione = $parseDate($em->data_assunzione ?? null);
                    $o->data_nascita = $parseDate($em->data_nasciata ?? null);
                    $o->tel = $em->tel !== null ? substr((string)$em->tel, 0, 30) : null;
                    $o->tel_az = $em->tel_az !== null ? substr((string)$em->tel_az, 0, 30) : null;
                    $o->valutatore = !empty($em->valutatore);
                    $o->dimesso = !empty($em->resigned);
                    $o->path_drive = $em->path_drive;
                    $o->reparto_id = $r->id;
                    $o->centro_id = $c->id;
                    $o->numero_anni_visita_medica = 4;
                    $o->company_id = 'metallurgica';
                    $o->save();

                    // Sincronizzazione con il progetto Dipendenti
                    $this->syncToDipendentiProject($o);

                    // Sincronizzazione vecchio portale in coda
                    dispatch(new EmployeeSyncPortal($o->id));

                    // Importazione formazioni obbligatorie e professionali dal vecchio gestionale
                    $this->importMandatoryTrainings($o);
                    $this->importProfessionalTrainings($o);

                    $importedCount++;
                    Log::info('Dipendente importato correttamente: ' . $matricola);
                } catch (\Exception $e) {
                    $skippedCount++;
                    Log::error('Errore importazione dipendente ' . ($matricola ?: '?') . ': ' . $e->getMessage());
                    continue;
                }
            }

            $message = "Importazione completata. Importati/Aggiornati $importedCount dipendenti.";
            if ($skippedCount > 0) {
                $message .= " Saltati $skippedCount record (vedi log per dettagli).";
            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'color' => $skippedCount > 0 ? 'warning' : 'success',
                'skipped' => $skippedCount
            ]);
        } catch (\Exception $e) {
            Log::error('Errore durante importazione dipendenti: ' . $e->getMessage());
            Log::error('Trace: ' . $e->getTraceAsString());
            return response()->json([
                'success' => false,
                'message' => 'Errore durante l\'importazione: ' . $e->getMessage(),
                'color' => 'error'
            ], 500);
        }
    }

    public function store(Request $request)
    {
        // 1. Validazione dei dati in ingresso
        $request->validate([
            'nome' => 'required|string|max:100',
            'cognome' => 'required|string|max:100',
            'matricola' => 'required|string|max:50|unique:hr_employees,matricola',
            'company_id' => 'required|string',
            'reparto_id' => 'required|uuid',
            'ruolo_ids' => 'required|array',
            'ruolo_ids.*' => 'uuid|exists:hr_roles,id',
            'centro_id' => 'required|uuid',
            'sesso' => 'required|string|in:m,f',
            'email' => 'nullable|email|max:150',
            'data_assunzione' => 'nullable|date',
            'data_nascita' => 'nullable|date',
            'data_ultima_visita' => 'nullable|date',
            'numero_anni_visita_medica' => 'nullable|integer|min:0'
        ]);

        try {
            DB::beginTransaction();

            $obj = new HrEmployee();
            
            // Formattazione coerente con i nomi composti (es. "Jean Paul")
            $obj->nome = Str::title(trim($request->nome));
            $obj->cognome = Str::title(trim($request->cognome));
            $obj->nome_completo = $obj->cognome . ' ' . $obj->nome;
            
            $obj->email = $request->email;
            $obj->matricola = trim($request->matricola);
            $obj->data_assunzione = $request->data_assunzione;
            $obj->data_nascita = $request->data_nascita;
            $obj->tel = $request->tel;
            $obj->tel_az = $request->tel_az;
            $obj->valutatore = !empty($request->valutatore);
            $obj->reparto_id = $request->reparto_id;
            $obj->centro_id = $request->centro_id;
            $obj->sesso = $request->sesso;
            $obj->data_ultima_visita = $request->data_ultima_visita;
            $obj->numero_anni_visita_medica = $request->numero_anni_visita_medica ?? 4;

            // Calcolo pulito della scadenza tramite Carbon
            if ($obj->data_ultima_visita && $obj->numero_anni_visita_medica) {
                $obj->data_scadenza_visita = Carbon::parse($obj->data_ultima_visita)
                    ->addYears($obj->numero_anni_visita_medica)
                    ->toDateString();
            }

            // Assegnazione casuale dell'avatar
            if ($obj->sesso == 'm') {
                $obj->avatar = 'images/avatars/m_' . rand(1, 4) . '.png';
            } else {
                $obj->avatar = 'images/avatars/f_' . rand(1, 4) . '.png';
            }

            $obj->company_id = $request->company_id;

            // Gestione protetta di Google Drive per evitare blocco se l'API di Google fallisce
            try {
                $settingService = new SettingService();
                $dipendentiFolderId = $settingService->get('google_drive_dipendenti_folder_id');
                
                if (empty($dipendentiFolderId)) {
                    Log::error("Google Drive Folder ID for Dipendenti non configurato nei settings");
                    $obj->path_drive = null;
                } else {
                    $pathDrive = GoogleDrive::add_folder(
                        [$dipendentiFolderId], 
                        $obj->matricola . ' ( ' . $obj->nome_completo . ' )', 
                        'google', 
                        false
                    );
                    $obj->path_drive = $pathDrive ?: null;
                }
            } catch (\Exception $driveEx) {
                Log::error("Errore creazione cartella Google Drive per il dipendente {$obj->nome_completo}: " . $driveEx->getMessage());
                $obj->path_drive = null;
            }

            if (empty($obj->path_drive)) {
                Log::error("Creazione cartella Google Drive fallita per il dipendente {$obj->nome_completo} (matricola {$obj->matricola}). Il job delle formazioni non sara dispatchato.");
            }

            $obj->save();

            $obj->roles()->sync($request->ruolo_ids);

            // Verifica se il dipendente esiste già nel DB Dipendenti
            $existingDipEmployee = DipEmployee::where('employee_id', $obj->matricola)->first();
            $employeeExistsInDipendenti = $existingDipEmployee !== null;

            // Sincronizzazione con il progetto Dipendenti: crea Employee + User nel DB Dipendenti
            $this->syncToDipendentiProject($obj);

            DB::commit();

            // Creazione formazioni obbligatorie in coda solo se path_drive e valido
            if (!empty($obj->path_drive)) {
                dispatch(new HrCreazioneFormazioniAutomatiche($obj->id, Auth::id()));
            }

            // Sincronizzazione vecchio portale in coda
            dispatch(new EmployeeSyncPortal($obj->id));

            $response = [
                'success' => true,
                'message' => 'Messaggi.Dipendente-Aggiunto',
                'color' => 'success',
                'obj' => $obj,
            ];

            // Aggiungi avviso se il dipendente esisteva già nel DB Dipendenti
            if ($employeeExistsInDipendenti) {
                $response['warning'] = 'Il dipendente era già presente nel database Dipendenti ed è stato aggiornato.';
            }

            return response()->json($response);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Errore durante il salvataggio del dipendente: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Errore durante il salvataggio: ' . $e->getMessage(),
                'color' => 'error'
            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        $obj = HrEmployee::find($id);
        if (!$obj) {
            return response()->json([
                'success' => false,
                'message' => 'Dipendente non trovato',
                'color' => 'error'
            ], 404);
        }

        // 1. Validazione dei dati in ingresso
        $request->validate([
            'nome' => 'required|string|max:100',
            'cognome' => 'required|string|max:100',
            'matricola' => 'required|string|max:50|unique:hr_employees,matricola,' . $id . ',id',
            'company_id' => 'required|string',
            'reparto_id' => 'required|uuid',
            'ruolo_ids' => 'required|array',
            'ruolo_ids.*' => 'uuid|exists:hr_roles,id',
            'centro_id' => 'required|uuid',
            'sesso' => 'required|string|in:m,f',
            'email' => 'nullable|email|max:150',
            'data_assunzione' => 'nullable|date',
            'data_nascita' => 'nullable|date',
            'data_ultima_visita' => 'nullable|date',
            'numero_anni_visita_medica' => 'nullable|integer|min:0'
        ]);

        try {
            DB::beginTransaction();

            // Rileva se nome, cognome o matricola sono cambiati per aggiornare Google Drive
            $formattedNome = Str::title(trim($request->nome));
            $formattedCognome = Str::title(trim($request->cognome));
            $formattedMatricola = trim($request->matricola);

            $editDrive = false;
            if ($obj->nome !== $formattedNome || $obj->cognome !== $formattedCognome || $obj->matricola !== $formattedMatricola) {
                $editDrive = true;
            }

            $obj->nome = $formattedNome;
            $obj->cognome = $formattedCognome;
            $obj->nome_completo = $obj->cognome . ' ' . $obj->nome;
            $obj->email = $request->email;
            $obj->matricola = $formattedMatricola;
            $obj->data_assunzione = $request->data_assunzione;
            $obj->data_nascita = $request->data_nascita;
            $obj->tel = $request->tel;
            $obj->tel_az = $request->tel_az;
            $obj->reparto_id = $request->reparto_id;
            $obj->centro_id = $request->centro_id;
            
            // Gestione coerente dell'avatar: assegna solo se sesso è cambiato o se manca l'avatar
            if ($obj->sesso !== $request->sesso || empty($obj->avatar)) {
                if ($request->sesso == 'm') {
                    $obj->avatar = 'images/avatars/m_' . rand(1, 4) . '.png';
                } else {
                    $obj->avatar = 'images/avatars/f_' . rand(1, 4) . '.png';
                }
            }
            $obj->sesso = $request->sesso;

            $wasDimesso = $obj->dimesso;
            $obj->dimesso = !empty($request->dimesso);
            $obj->valutatore = !empty($request->valutatore);
            $obj->company_id = $request->company_id;

            // Salvataggio dei dati visita medica (corregge bug in cui non venivano salvati nell'update)
            $obj->data_ultima_visita = $request->data_ultima_visita;
            $obj->numero_anni_visita_medica = $request->numero_anni_visita_medica ?? 4;

            // Ricalcolo Carbon della data scadenza visita medica
            if ($obj->data_ultima_visita && $obj->numero_anni_visita_medica) {
                $obj->data_scadenza_visita = Carbon::parse($obj->data_ultima_visita)
                    ->addYears($obj->numero_anni_visita_medica)
                    ->toDateString();
            } else {
                $obj->data_scadenza_visita = null;
            }

            $obj->save();

            $obj->roles()->sync($request->ruolo_ids);

            // Verifica se il dipendente esiste già nel DB Dipendenti
            $existingDipEmployee = DipEmployee::where('employee_id', $obj->matricola)->first();
            $employeeExistsInDipendenti = $existingDipEmployee !== null;

            // Sincronizzazione con il progetto Dipendenti: aggiorna Employee + User nel DB Dipendenti
            // Solo se force_sync è true, o il dipendente non esiste, o lo stato dimesso è cambiato
            if ($request->get('force_sync') || !$employeeExistsInDipendenti || ($wasDimesso !== $obj->dimesso)) {
                $this->syncToDipendentiProject($obj);
            }

            DB::commit();

            // Rinominazione asincrona e sicura della cartella Google Drive tramite Job in coda
            if ($editDrive && !empty($obj->path_drive)) {
                dispatch(new EmployeeDriver($obj->id));
            }

            $response = [
                'success' => true,
                'message' => 'Messaggi.Dipendente-Modificato',
                'color' => 'success',
                'obj' => $obj
            ];

            // Aggiungi avviso se il dipendente esiste nel DB Dipendenti e non è stato sincronizzato
            if ($employeeExistsInDipendenti && !$request->get('force_sync')) {
                $response['warning'] = 'Il dipendente è già presente nel database Dipendenti. Vuoi sincronizzare le nuove informazioni?';
                $response['sync_required'] = true;
            } elseif ($employeeExistsInDipendenti && $request->get('force_sync')) {
                $response['info'] = 'Il dipendente è stato sincronizzato con il database Dipendenti.';
            }

            return response()->json($response);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Errore durante la modifica del dipendente: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Errore durante la modifica: ' . $e->getMessage(),
                'color' => 'error'
            ], 500);
        }
    }

    public function view($id)
    {
        $obj = HrEmployee::with(['department', 'centerCost', 'roles'])->find($id);

        return response()->json($obj);
    }

    public function syncToDipendenti($id)
    {
        $employee = HrEmployee::find($id);

        if (!$employee) {
            return response()->json([
                'success' => false,
                'message' => 'Dipendente non trovato',
                'color' => 'error'
            ], 404);
        }

        try {
            $this->syncToDipendentiProject($employee);

            return response()->json([
                'success' => true,
                'message' => 'Sincronizzazione completata con successo',
                'color' => 'success'
            ]);
        } catch (\Exception $e) {
            Log::error("Errore sincronizzazione manuale per dipendente {$employee->matricola}: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Errore durante la sincronizzazione: ' . $e->getMessage(),
                'color' => 'error'
            ], 500);
        }
    }

    public function addQuickAbsence(Request $request)
    {
        $request->validate([
            'employee_id' => 'required|uuid|exists:hr_employees,id',
            'data' => 'required|date',
            'tipologia' => 'required|integer|in:3,4', // 3=Malattia, 4=Assenza
            'note' => 'nullable|string|max:500',
        ]);

        try {
            DB::beginTransaction();

            $employee = HrEmployee::find($request->employee_id);

            // Verifica se esiste già un'assenza per questo dipendente e giorno
            $existing = HrHoursRequestedDetail::where('dipendente_matricola', $employee->matricola)
                ->where('data', $request->data)
                ->whereIn('tipologia', [3, 4])
                ->where('confermato', true)
                ->whereHas('richiesta', function($query) {
                    $query->where('stato', 1);
                })
                ->first();

            if ($existing) {
                // Aggiorna la tipologia esistente invece di creare un duplicato
                $existing->tipologia = $request->tipologia;
                $existing->save();
                $richiesta = $existing->richiesta;
                $richiesta->tipologia = $request->tipologia;
                $richiesta->save();

                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => 'Assenza aggiornata con successo',
                    'color' => 'success'
                ]);
            }

            // Crea la richiesta principale
            $richiesta = new HrHoursRequested();
            $richiesta->dipendente_matricola = $employee->matricola;
            $richiesta->dipendente_nome = $employee->nome;
            $richiesta->dipendente_cognome = $employee->cognome;
            $richiesta->tipologia = $request->tipologia;
            $richiesta->data_richiesta = Carbon::now();
            $richiesta->centro_di_costo = $employee->centerCost?->centro_di_costo;
            $richiesta->note = $request->note;
            $richiesta->stato = 1; // Auto-approvato
            $richiesta->bacheca_id = 0; // 0 = quick absence (auto-approved, no external bacheca)
            $richiesta->bacheca_dipendente_id = $employee->matricola;
            $richiesta->save();

            // Crea il dettaglio del giorno
            $dettaglio = new HrHoursRequestedDetail();
            $dettaglio->richiesta_id = $richiesta->id;
            $dettaglio->dipendente_matricola = $employee->matricola;
            $dettaglio->data = $request->data;
            $dettaglio->confermato = true;
            $dettaglio->tipologia = $request->tipologia;
            $dettaglio->bacheca_id = $richiesta->bacheca_id;
            $dettaglio->bacheca_dipendente_id = $richiesta->bacheca_dipendente_id;
            $dettaglio->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Assenza inserita con successo',
                'color' => 'success'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Errore inserimento assenza rapida: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Errore durante l\'inserimento: ' . $e->getMessage(),
                'color' => 'error'
            ], 500);
        }
    }

    public function updateQuickAbsence(Request $request)
    {
        $request->validate([
            'employee_id' => 'required|uuid|exists:hr_employees,id',
            'data' => 'required|date',
            'tipologia' => 'required|integer|in:3,4', // 3=Malattia, 4=Assenza
        ]);

        try {
            DB::beginTransaction();

            $employee = HrEmployee::find($request->employee_id);

            // Find all existing details for this employee and date with different tipologia
            $dettagli = HrHoursRequestedDetail::where('dipendente_matricola', $employee->matricola)
                ->where('data', $request->data)
                ->where('tipologia', '!=', $request->tipologia)
                ->where('confermato', true)
                ->whereHas('richiesta', function($query) {
                    $query->where('stato', 1);
                })
                ->get();

            if ($dettagli->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Assenza non trovata o non modificabile',
                    'color' => 'error'
                ], 404);
            }

            // Update all matching details and their parent requests
            $richiestaIds = [];
            foreach ($dettagli as $dettaglio) {
                $dettaglio->tipologia = $request->tipologia;
                $dettaglio->save();
                $richiestaIds[] = $dettaglio->richiesta_id;
            }

            // Update parent requests
            HrHoursRequested::whereIn('id', array_unique($richiestaIds))->update(['tipologia' => $request->tipologia]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Assenza aggiornata con successo',
                'color' => 'success'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Errore aggiornamento assenza rapida: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Errore durante l\'aggiornamento: ' . $e->getMessage(),
                'color' => 'error'
            ], 500);
        }
    }

    public function deleteQuickAbsence(Request $request)
    {
        $request->validate([
            'employee_id' => 'required|uuid|exists:hr_employees,id',
            'data' => 'required|date',
        ]);

        try {
            DB::beginTransaction();

            $employee = HrEmployee::find($request->employee_id);

            // Find ALL existing details for this employee and date (malattia or assenza)
            $dettagli = HrHoursRequestedDetail::where('dipendente_matricola', $employee->matricola)
                ->where('data', $request->data)
                ->whereIn('tipologia', [3, 4])
                ->where('confermato', true)
                ->whereHas('richiesta', function($query) {
                    $query->where('stato', 1);
                })
                ->get();

            if ($dettagli->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Assenza non trovata o non eliminabile',
                    'color' => 'error'
                ], 404);
            }

            $richiestaIds = $dettagli->pluck('richiesta_id')->unique()->toArray();

            // Delete ALL matching details
            HrHoursRequestedDetail::where('dipendente_matricola', $employee->matricola)
                ->where('data', $request->data)
                ->whereIn('tipologia', [3, 4])
                ->where('confermato', true)
                ->whereHas('richiesta', function($query) {
                    $query->where('stato', 1);
                })
                ->delete();

            // Delete parent requests that have no more details
            foreach ($richiestaIds as $richiestaId) {
                $otherDetails = HrHoursRequestedDetail::where('richiesta_id', $richiestaId)->count();
                if ($otherDetails === 0) {
                    HrHoursRequested::where('id', $richiestaId)->delete();
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Assenza eliminata con successo',
                'color' => 'success'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Errore eliminazione assenza rapida: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Errore durante l\'eliminazione: ' . $e->getMessage(),
                'color' => 'error'
            ], 500);
        }
    }

    public function get_dipendenti()
    {
        $objs = DB::table('hr_employees')
            ->select('id','nome_completo','matricola',DB::raw("CONCAT(nome_completo,' - ',matricola) AS titolo"))
            ->where('dimesso',false)
            ->orderBy('nome_completo', 'asc') //order in descending order
            ->get();

        return response()->json($objs);
    }

    /**
     * Sincronizza il dipendente MbTs con il progetto Dipendenti:
     * crea o aggiorna Employee + User nel database del progetto Dipendenti.
     */
    private function syncToDipendentiProject(HrEmployee $employee): void
    {
        try {
            // Force a fresh connection to the external Dipendenti DB to avoid
            // stale/idle connection timeouts (SQLSTATE[HY000] [2002]).
            DB::connection('mysql_dipendenti')->reconnect();

            // Se il dipendente risulta dimesso, propaga la disattivazione alla Bacheca
            if ($employee->dimesso) {
                $this->syncDimissioniToDipendentiProject($employee);
                return;
            }

            // Recupera la lavorazione dal reparto del dipendente
            $lavorazione = null;
            $departmentId = null;

            if ($employee->reparto_id) {
                $department = HrDepartment::find($employee->reparto_id);
                if ($department) {
                    $lavorazione = $this->mapLavorazione($department->lavorazione);

                    // Override da sigla reparto: Ofc → Ottico, Cc → Rame
                    $lavorazione = $this->mapLavorazioneFromReparto($department->reparto) ?? $lavorazione;

                    // Recupera o crea il department nel database Dipendenti
                    // Cerca prima per department_name per evitare duplicati
                    $dipDepartment = DipDepartment::where('department_name', $department->reparto)->first();
                    if (!$dipDepartment) {
                        // Se non esiste per nome, cerca per department_id
                        $dipDepartment = DipDepartment::where('department_id', $department->id)->first();
                    }
                    if (!$dipDepartment) {
                        // Crea il department se non esiste né per nome né per ID
                        $dipDepartment = new DipDepartment();
                        $dipDepartment->department_name = $department->reparto;
                        $dipDepartment->department_id = $department->id;
                        $dipDepartment->save();
                    }
                    $departmentId = $dipDepartment->id;
                }
            }

            // Cerca un dipendente esistente nel DB Dipendenti tramite la matricola
            $dipEmployee = DipEmployee::where('employee_id', $employee->matricola)->first();

            $cleanEmail = !empty(trim($employee->email ?? '')) ? trim($employee->email) : null;

            if (!$dipEmployee) {
                // --- CREAZIONE DIPENDENTE ---
                $dipEmployee = new DipEmployee();
                $dipEmployee->name = $employee->nome;
                $dipEmployee->cognome = $employee->cognome;
                $dipEmployee->employee_id = $employee->matricola;
                $dipEmployee->email = $cleanEmail;
                $dipEmployee->phone = $employee->tel;
                $dipEmployee->date_of_birth = $employee->data_nascita;
                $dipEmployee->hire_date = $employee->data_assunzione;
                $dipEmployee->company_id = $this->mapCompanyId($employee->company_id);
                $dipEmployee->processing = $lavorazione;
                $dipEmployee->department_id = $departmentId;
                $dipEmployee->deleted = false;
                $dipEmployee->save();
            } else {
                // --- AGGIORNAMENTO DIPENDENTE ---
                $dipEmployee->name = $employee->nome;
                $dipEmployee->cognome = $employee->cognome;
                $dipEmployee->employee_id = $employee->matricola;
                $dipEmployee->email = $cleanEmail;
                $dipEmployee->phone = $employee->tel;
                $dipEmployee->date_of_birth = $employee->data_nascita;
                $dipEmployee->hire_date = $employee->data_assunzione;
                $dipEmployee->company_id = $this->mapCompanyId($employee->company_id);
                $dipEmployee->processing = $lavorazione;
                $dipEmployee->department_id = $departmentId;
                $dipEmployee->deleted = false;
                $dipEmployee->save();
            }

            // Ricerca sicura dell'utente correlato nel DB Dipendenti:
            // 1. Cerca per user_id già collegato al dipendente
            $dipUser = null;
            if (!empty($dipEmployee->user_id)) {
                $dipUser = DipUser::find($dipEmployee->user_id);
            }

            // 2. Se non trovato, cerca per employee_id su DipUser
            if (!$dipUser && !empty($dipEmployee->id)) {
                $dipUser = DipUser::where('employee_id', $dipEmployee->id)->first();
            }

            // 3. Se non trovato e l'email è presente, cerca per email solo se l'utente non appartiene già a un altro dipendente
            if (!$dipUser && !empty($cleanEmail)) {
                $candidateUser = DipUser::where('email', $cleanEmail)->first();
                if ($candidateUser && (empty($candidateUser->employee_id) || $candidateUser->employee_id == $dipEmployee->id)) {
                    $dipUser = $candidateUser;
                }
            }

            // Gestione utente
            if (!$dipUser) {
                // --- CREAZIONE UTENTE ---
                // Genera username univoco (nome.cognome)
                $baseUsername = strtolower(preg_replace('/[^a-zA-Z0-9._-]/', '', Str::ascii(trim($employee->nome) . '.' . trim($employee->cognome))));
                if (empty($baseUsername) || $baseUsername === '.') {
                    $baseUsername = 'user.' . trim($employee->matricola);
                }

                $username = $baseUsername;
                $counter = 1;
                while (DipUser::where('username', $username)->exists()) {
                    $username = $baseUsername . $counter;
                    $counter++;
                }

                $dipUser = new DipUser();
                $dipUser->nome = $employee->nome;
                $dipUser->cognome = $employee->cognome;
                $dipUser->email = $cleanEmail;
                $dipUser->username = $username;
                $dipUser->password = Hash::make('22' . $employee->matricola);
                $dipUser->role = [DipUser::ROLE_EMPLOYEE];
                $dipUser->password_reset_required = true;
                $dipUser->employee_id = $dipEmployee->id;
                $dipUser->disabled = false;
                $dipUser->save();
            } else {
                // --- AGGIORNAMENTO UTENTE ---
                $dipUser->nome = $employee->nome;
                $dipUser->cognome = $employee->cognome;
                $dipUser->email = $cleanEmail;
                if ($dipUser->employee_id != $dipEmployee->id) {
                    $dipUser->employee_id = $dipEmployee->id;
                }
                // Se l'utente era stato disattivato per dimissioni (ruolo vuoto), ripristina il ruolo dipendente e resetta password
                if (empty($dipUser->role) || !in_array(DipUser::ROLE_EMPLOYEE, (array)$dipUser->role)) {
                    $dipUser->role = [DipUser::ROLE_EMPLOYEE];
                    $dipUser->password = Hash::make('22' . $employee->matricola);
                    $dipUser->password_reset_required = true;
                    $dipUser->disabled = false;
                }
                $dipUser->save();
            }

            // Collegamento bidirezionale dipendente-utente
            if ($dipEmployee->user_id != $dipUser->id) {
                $dipEmployee->user_id = $dipUser->id;
                $dipEmployee->save();
            }
        } catch (\Exception $e) {
            Log::error("Errore sincronizzazione progetto Dipendenti per matricola {$employee->matricola}: " . $e->getMessage());
        }
    }

    /**
     * Propaga le dimissioni del dipendente alla Bacheca (mysql_dipendenti):
     * disattiva l'account utente (svuota ruoli, invalida password, elimina token API)
     * e rimuove il dipendente da squadre emergenza.
     */
    private function syncDimissioniToDipendentiProject(HrEmployee $employee): void
    {
        try {
            DB::connection('mysql_dipendenti')->reconnect();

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

            if ($dipUser) {
                $dipUser->role = [];
                $dipUser->password = Hash::make(Str::random(60));
                $dipUser->remember_token = null;
                $dipUser->disabled = true;
                $dipUser->save();

                DB::connection('mysql_dipendenti')
                    ->table('personal_access_tokens')
                    ->where('tokenable_id', $dipUser->id)
                    ->delete();

                Log::info("Account Bacheca disattivato per dimissioni: matricola {$employee->matricola} (user_id: {$dipUser->id})");
            }

            if ($dipEmployee) {
                $dipEmployee->squadra_emergenze = null;
                $dipEmployee->emergency_team_member_id = null;
                $dipEmployee->deleted = true;
                $dipEmployee->save();
            }
        } catch (\Exception $e) {
            Log::error("Errore disattivazione account Bacheca per dimissioni matricola {$employee->matricola}: " . $e->getMessage());
        }
    }

    /**
     * Mappa il company_id di MbTs con l'ID della tabella companies del progetto Dipendenti.
     */
    private function mapCompanyId(string $mbtsCompanyId): ?int
    {
        $map = [
            'metallurgica' => 1,
            'optotec' => 2,
        ];

        return $map[$mbtsCompanyId] ?? null;
    }

    /**
     * Mappa la lavorazione del reparto MbTs con il valore per il progetto Dipendenti.
     * Ottico → 1, Rame → 2, Entrambi → 3, null → null
     */
    private function mapLavorazione(?string $lavorazione): ?int
    {
        if (!$lavorazione) {
            return null;
        }

        $map = [
            'Ottico' => 1,
            'Rame' => 2,
            'Entrambi' => 3,
        ];

        return $map[$lavorazione] ?? null;
    }

    /**
     * Ricava la lavorazione dalla sigla contenuta nel nome reparto.
     * Ofc → Ottico (1), Cc → Rame (2), altrimenti null.
     */
    private function mapLavorazioneFromReparto(?string $reparto): ?int
    {
        $r = strtoupper((string) $reparto);

        if (preg_match('/\bOFC\b/', $r)) {
            return 1;
        }

        if (preg_match('/\bC\.?C\.?\b/', $r)) {
            return 2;
        }

        return null;
    }

    public function report(Request $request)
    {
        $year = $request->get('year', Carbon::now()->year);
        $month = $request->get('month');
        $repartoId = $request->get('reparto_id');
        $centroDiCosto = $request->get('centro_di_costo');
        $companyId = $request->get('company_id');

        try {
            $startDate = Carbon::create($year, $month ? (int)$month : 1, 1)->startOfMonth();
            $endDate = $month ? $startDate->copy()->endOfMonth() : Carbon::create($year, 12, 31)->endOfMonth();
        } catch (\Exception $e) {
            return response()->json(['message' => 'Formato data non valido'], 400);
        }

        $query = HrEmployee::with(['department', 'centerCost'])
            ->where('dimesso', false);

        if ($companyId) {
            $companyIds = is_array($companyId) ? $companyId : [$companyId];
            $query->whereIn('company_id', $companyIds);
        }

        if ($repartoId) {
            $repartoIds = is_array($repartoId) ? $repartoId : [$repartoId];
            $query->whereIn('reparto_id', $repartoIds);
        }

        if ($centroDiCosto) {
            $centroDiCosti = is_array($centroDiCosto) ? $centroDiCosto : [$centroDiCosto];
            $query->whereIn('centro_id', $centroDiCosti);
        }

        $employees = $query->orderBy('cognome')->orderBy('nome')->get();
        $matricole = $employees->pluck('matricola')->filter()->toArray();

        $absencesQuery = HrHoursRequestedDetail::query()
            ->whereBetween('data', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')]);

        if (!empty($matricole)) {
            $absencesQuery->whereIn('dipendente_matricola', $matricole);
        }

        $absences = $absencesQuery->where('confermato', true)->get();
        $this->loadRichiestaRelation($absences);

        // Identifica richieste annullate (annullamenti approvati)
        $annullamentoTipologie = [101, 102, 105]; // Annulamento Ferie, 104, Permesso
        $annullamentiApprovati = $absences->filter(function($item) use ($annullamentoTipologie) {
            return in_array($item->richiesta->tipologia, $annullamentoTipologie) && $item->richiesta->stato === 1;
        });
        
        $bachecaIdAnnullati = $annullamentiApprovati->pluck('bacheca_id')->unique()->filter()->toArray();

        // Escludi i dettagli delle richieste originali che sono state annullate
        $absences = $absences->reject(function($item) use ($bachecaIdAnnullati) {
            return in_array($item->bacheca_id, $bachecaIdAnnullati) && !in_array($item->richiesta->tipologia, [101, 102, 105]);
        });

        // KPI totali
        $totalDays = $absences->count();
        $byTipologia = $absences->groupBy('richiesta.tipologia')->map(fn($group) => $group->count());
        $byMonth = $absences->groupBy(fn($item) => Carbon::parse($item->data)->format('Y-m'))->map(fn($group) => $group->count());
        $byMonthTipologia = $absences->groupBy(fn($item) => Carbon::parse($item->data)->format('Y-m'))->map(function($group) {
            return $group->groupBy('richiesta.tipologia')->map(fn($g) => $g->count());
        });
        $byDayTipologia = $absences->groupBy(fn($item) => Carbon::parse($item->data)->day)->map(function($group) {
            return $group->groupBy('richiesta.tipologia')->map(fn($g) => $g->count());
        });
        $byEmployeeTipologia = $absences->groupBy('dipendente_matricola')->map(function($group) {
            return $group->groupBy('richiesta.tipologia')->map(fn($g) => $g->count());
        });
        $byEmployee = $absences->groupBy('dipendente_matricola')->map(fn($group) => $group->count())->sortDesc()->take(10);

        // Tabella dettagliata
        $details = $absences->map(function($item) use ($employees) {
            $employee = $employees->firstWhere('matricola', $item->dipendente_matricola);
            return [
                'dipendente' => $employee->nome_completo ?? 'N/A',
                'matricola' => $item->dipendente_matricola,
                'reparto' => $employee->department?->nome ?? 'N/A',
                'centro_di_costo' => $employee->centerCost?->nome ?? 'N/A',
                'data' => $item->data,
                'tipologia' => $item->richiesta->tipologia,
                'tipologia_testo' => $this->getTipologiaTesto($item->richiesta->tipologia),
                'ora_inizio' => $item->ora_inizio,
                'ora_fine' => $item->ora_fine,
                'stato' => $item->richiesta->stato,
            ];
        })->sortBy('data')->values();

        return response()->json([
            'kpi' => [
                'total_days' => $totalDays,
                'by_tipologia' => $byTipologia,
                'by_month' => $byMonth,
                'by_month_tipologia' => $byMonthTipologia,
                'by_day_tipologia' => $byDayTipologia,
                'by_employee_tipologia' => $byEmployeeTipologia,
                'by_employee' => $byEmployee,
            ],
            'details' => $details,
        ]);
    }

    private function loadRichiestaRelation($details)
    {
        $richiestaIds = $details->pluck('richiesta_id')->unique()->values()->toArray();
        $richieste = collect();
        foreach (array_chunk($richiestaIds, 2000) as $chunk) {
            $richieste = $richieste->merge(HrHoursRequested::whereIn('id', $chunk)->get());
        }
        $richieste = $richieste->keyBy('id');
        $details->each(function ($detail) use ($richieste) {
            $detail->setRelation('richiesta', $richieste->get($detail->richiesta_id));
        });
        return $details;
    }

    public function dimissioni($id)
    {
        $employee = HrEmployee::findOrFail($id);

        if ($employee->dimesso) {
            return response()->json(['message' => 'Il dipendente risulta già dimesso'], 400);
        }

        $employee->dimesso = true;
        $employee->save();

        $accessCount = HrEmployeeAccess::where('employee_id', $id)->count();

        RevokeEmployeeAccesses::dispatch($id);

        // Disattiva account e revoca accessi nel progetto Dipendenti (Bacheca)
        $this->syncDimissioniToDipendentiProject($employee);

        return response()->json([
            'message' => 'Dimissioni registrate con successo. La revoca degli accessi Google Drive è in corso in background e l\'account Bacheca è stato disattivato.',
            'pending_accesses' => $accessCount,
        ]);
    }

    public function presenze(Request $request)
    {
        $month = $request->get('month', Carbon::now()->format('Y-m'));
        $repartoId = $request->get('reparto_id');
        $centroDiCosto = $request->get('centro_di_costo');
        $companyId = $request->get('company_id');

        try {
            $date = Carbon::parse($month . '-01');
        } catch (\Exception $e) {
            return response()->json(['message' => 'Formato mese non valido. Usa YYYY-MM'], 400);
        }

        $startDate = $date->copy()->startOfMonth();
        $endDate = $date->copy()->endOfMonth();
        $daysInMonth = $date->daysInMonth;

        $query = HrEmployee::with(['department', 'centerCost'])
            ->where('dimesso', false);

        if ($companyId) {
            $companyIds = is_array($companyId) ? $companyId : [$companyId];
            $query->whereIn('company_id', $companyIds);
        }

        if ($repartoId) {
            $repartoIds = is_array($repartoId) ? $repartoId : [$repartoId];
            $query->whereIn('reparto_id', $repartoIds);
        }

        if ($centroDiCosto) {
            $centroDiCosti = is_array($centroDiCosto) ? $centroDiCosto : [$centroDiCosto];
            $query->whereIn('centro_id', $centroDiCosti);
        }

        $employees = $query->orderBy('cognome')->orderBy('nome')->get();

        $matricole = $employees->pluck('matricola')->filter()->toArray();

        $absencesQuery = HrHoursRequestedDetail::query()
            ->whereBetween('data', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')]);

        if (!empty($matricole)) {
            $absencesQuery->whereIn('dipendente_matricola', $matricole);
        }

        $absences = $absencesQuery
            ->where('confermato', true)
            ->get();
        $this->loadRichiestaRelation($absences);
        $absences = $absences->groupBy('dipendente_matricola');

        // Identifica richieste annullate (annullamenti approvati)
        $annullamentoTipologie = [101, 102, 105]; // Annulamento Ferie, 104, Permesso
        $allAbsences = $absences->flatten();
        $annullamentiApprovati = $allAbsences->filter(function($item) use ($annullamentoTipologie) {
            return in_array($item->richiesta->tipologia, $annullamentoTipologie) && $item->richiesta->stato === 1;
        });
        
        $bachecaIdAnnullati = $annullamentiApprovati->pluck('bacheca_id')->unique()->filter()->toArray();

        // Escludi i dettagli delle richieste originali che sono state annullate
        $absences = $absences->map(function($group) use ($bachecaIdAnnullati) {
            return $group->reject(function($item) use ($bachecaIdAnnullati) {
                return in_array($item->bacheca_id, $bachecaIdAnnullati) && !in_array($item->richiesta->tipologia, [101, 102, 105]);
            });
        });

        // Fetch shifts from mysql_dipendenti using employee_id instead of matricola
        $shifts = DB::connection('mysql_dipendenti')
            ->table('employee_shifts as es')
            ->join('employees as e', 'es.employee_id', '=', 'e.id')
            ->whereIn('e.employee_id', $matricole)
            ->whereBetween('es.shift_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->select('es.*', 'e.employee_id as matricola')
            ->get()
            ->groupBy('matricola');

        $italianHolidays = $this->getItalianHolidays($date->year);

        $matrix = [];
        foreach ($employees as $employee) {
            $row = [
                'id' => $employee->id,
                'matricola' => $employee->matricola,
                'nome_completo' => $employee->nome_completo,
                'reparto' => $employee->department?->nome ?? '',
                'centro_di_costo' => $employee->centerCost?->nome ?? '',
            ];

            $employeeAbsences = $absences->get($employee->matricola, collect());
            $employeeShifts = $shifts->get($employee->matricola, collect());

            for ($day = 1; $day <= $daysInMonth; $day++) {
                $currentDate = $date->copy()->day($day);
                $dateStr = $currentDate->format('Y-m-d');

                $dayData = [
                    'data' => $dateStr,
                    'giorno_settimana' => $currentDate->dayName,
                    'festivo' => in_array($dateStr, $italianHolidays),
                    'assenza' => null,
                    'turno' => null,
                ];

                foreach ($employeeAbsences as $absence) {
                    if ($absence->data === $dateStr) {
                        $dayData['assenza'] = [
                            'tipologia' => $absence->richiesta->tipologia,
                            'tipologia_testo' => $this->getTipologiaTesto($absence->richiesta->tipologia),
                            'ora_inizio' => $absence->ora_inizio,
                            'ora_fine' => $absence->ora_fine,
                        ];
                        break;
                    }
                }

                foreach ($employeeShifts as $shift) {
                    if ((string) $shift->shift_date === $dateStr) {
                        $dayData['turno'] = [
                            'type' => $shift->type,
                            'machine' => $shift->machine,
                        ];
                        break;
                    }
                }

                $row["day_{$day}"] = $dayData;
            }

            $matrix[] = $row;
        }

        return response()->json([
            'month' => $month,
            'days_in_month' => $daysInMonth,
            'holidays' => $italianHolidays,
            'employees' => $matrix,
        ]);
    }

    private function getItalianHolidays($year)
    {
        $holidays = [];

        $fixedHolidays = [
            '01-01', // Capodanno
            '01-06', // Epifania
            '04-25', // Festa della Liberazione
            '05-01', // Festa del Lavoro
            '06-02', // Festa della Repubblica
            '08-15', // Ferragosto
            '11-01', // Tutti i Santi
            '12-08', // Immacolata
            '12-25', // Natale
            '12-26', // Santo Stefano
        ];

        foreach ($fixedHolidays as $date) {
            $holidays[] = $year . '-' . $date;
        }

        $easter = $this->getEasterDate($year);
        $holidays[] = $easter->format('Y-m-d'); // Pasqua
        $holidays[] = $easter->copy()->addDay()->format('Y-m-d'); // Pasquetta

        return $holidays;
    }

    private function getEasterDate($year)
    {
        $a = $year % 19;
        $b = floor($year / 100);
        $c = $year % 100;
        $d = floor($b / 4);
        $e = $b % 4;
        $f = floor((($b + 8) / 25));
        $g = floor((($b - $f + 1) / 3));
        $h = ((19 * $a) + $b - $d - $g + 15) % 30;
        $i = floor($c / 4);
        $k = $c % 4;
        $l = (32 + (2 * $e) + (2 * $i) - $h - $k) % 7;
        $m = floor((($a + (11 * $h) + (22 * $l)) / 451));

        $month = floor((($h + $l - (7 * $m) + 114) / 31));
        $day = ((($h + $l - (7 * $m) + 114) % 31) + 1);

        return Carbon::create($year, $month, $day);
    }

    private function getTipologiaTesto($tipologiaId)
    {
        switch ($tipologiaId) {
            case 1: return 'Ferie';
            case 2: return '104';
            case 3: return 'Malattie';
            case 4: return 'Assenza';
            case 5: return 'Permesso';
            default: return 'Sconosciuta';
        }
    }

    /**
     * Importa le formazioni obbligatorie dal vecchio gestionale (mysql_old.trainings)
     * nel nuovo sistema (HrTraining + HrEmployeeTrainingMandatory).
     */
    private function importMandatoryTrainings(HrEmployee $employee): void
    {
        try {
            $trainings = DB::connection('mysql_old')
                ->table('trainings')
                ->join('training__coursses', 'trainings.type_training', 'training__coursses.id')
                ->where('training__coursses.mandatory', 1)
                ->whereIn('trainings.employee', function ($query) use ($employee) {
                    $query->select('id')
                        ->from('employees')
                        ->where('matricola', $employee->matricola);
                })
                ->select('trainings.*', 'training__coursses.training as training_name')
                ->get();

            Log::info('Formazioni obbligatorie trovate per matricola ' . $employee->matricola . ': ' . $trainings->count());

            foreach ($trainings as $training) {
                $hrTraining = HrTraining::firstOrCreate(
                    ['formazione' => $training->training_name],
                    [
                        'tipologia' => 'obbligatoria',
                        'obbligatorio' => true,
                        'auto_creazione' => false,
                    ]
                );

                $employeeTraining = HrEmployeeTrainingMandatory::where('employee_id', $employee->id)
                    ->where('formazione_id', $hrTraining->id)
                    ->first();

                if (!$employeeTraining) {
                    $employeeTraining = new HrEmployeeTrainingMandatory();
                    $employeeTraining->employee_id = $employee->id;
                    $employeeTraining->formazione_id = $hrTraining->id;
                    $employeeTraining->data_formazione = null;
                    $employeeTraining->utente_id = Auth::id();
                }

                $employeeTraining->data_scadenza = $training->date_expiration;
                $employeeTraining->path_drive = $training->path_drive;
                $employeeTraining->save();
            }
        } catch (\Exception $e) {
            Log::error("Errore importazione formazioni obbligatorie per matricola {$employee->matricola}: " . $e->getMessage());
        }
    }

    /**
     * Importa le formazioni professionali dal vecchio gestionale (mysql_old.training_professions)
     * nel nuovo sistema (HrTraining + HrEmployeeTrainingProfessional).
     */
    private function importProfessionalTrainings(HrEmployee $employee): void
    {
        try {
            $trainings = DB::connection('mysql_old')
                ->table('training_professions')
                ->whereIn('employee', function ($query) use ($employee) {
                    $query->select('id')
                        ->from('employees')
                        ->where('matricola', $employee->matricola);
                })
                ->get();

            Log::info('Formazioni professionali trovate per matricola ' . $employee->matricola . ': ' . $trainings->count());

            foreach ($trainings as $training) {
                $hrTraining = HrTraining::firstOrCreate(
                    ['formazione' => $training->title],
                    [
                        'tipologia' => 'professionale',
                        'obbligatorio' => false,
                        'auto_creazione' => false,
                    ]
                );

                $employeeTraining = HrEmployeeTrainingProfessional::where('employee_id', $employee->id)
                    ->where('formazione_id', $hrTraining->id)
                    ->where('data_formazione', $training->data_created)
                    ->first();

                if (!$employeeTraining) {
                    $employeeTraining = new HrEmployeeTrainingProfessional();
                    $employeeTraining->employee_id = $employee->id;
                    $employeeTraining->formazione_id = $hrTraining->id;
                    $employeeTraining->formazione = $training->title;
                    $employeeTraining->data_formazione = $training->data_created;
                    $employeeTraining->tipologia = 2;
                    $employeeTraining->utente_id = Auth::id();
                }

                $employeeTraining->path_drive = $training->driver_id;
                $employeeTraining->save();
            }
        } catch (\Exception $e) {
            Log::error("Errore importazione formazioni professionali per matricola {$employee->matricola}: " . $e->getMessage());
        }
    }
}
