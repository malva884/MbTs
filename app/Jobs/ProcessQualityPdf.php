<?php

namespace App\Jobs;

use App\Models\JobLog;
use App\Models\WfOrder;
use App\Services\GoogleDrive;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use setasign\Fpdi\Fpdi;

class ProcessQualityPdf implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Il numero di volte che il job può essere tentato in caso di errore (es. timeout API).
     */
    public $tries = 3;

    /**
     * Il numero di secondi per cui il job può girare prima di andare in timeout.
     */
    public $timeout = 120;

    /**
     * Il numero di secondi per cui mantenere il lock di unicità del Job.
     */
    public $uniqueFor = 600;

    protected $percorsoTransito;
    protected $generaPdfScartiSeparato;

    /**
     * ID univoco del Job per prevenire duplicati in coda.
     */
    public function uniqueId(): string
    {
        return md5($this->percorsoTransito);
    }

    /**
     * Crea una nuova istanza del Job passando il percorso del file da elaborare.
     */
    public function __construct($percorsoTransito, $generaPdfScartiSeparato = false)
    {
        $this->percorsoTransito = $percorsoTransito;
        $this->generaPdfScartiSeparato = $generaPdfScartiSeparato;
    }

    /**
     * Esecuzione del Job.
     */
    public function handle()
    {
        $nomeFileOriginale = basename($this->percorsoTransito);
        // Forza una nuova istanza dell'adapter Drive: nel worker long-running
        // la cache path->fileId non viene invalidata dopo move()/rename e
        // farebbe fallire exists() su file riprocessati con lo stesso percorso.
        Storage::forgetDisk('quality_pdf_drive');
        $disk = Storage::disk('quality_pdf_drive');

        // Crea log entry per questo job
        $jobLog = JobLog::create([
            'job_name' => 'ProcessQualityPdf',
            'job_type' => 'queue',
            'status' => 'running',
            'started_at' => now(),
            'payload' => [
                'file' => $nomeFileOriginale,
                'path' => $this->percorsoTransito,
            ],
        ]);

        // Se per qualche motivo il file non esiste più su Drive, cancella il job senza errore
        if (!$disk->exists($this->percorsoTransito)) {
            $jobLog->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_message' => "Il file {$this->percorsoTransito} non esiste più su Drive (probabilmente già processato).",
            ]);
            Log::warning("Job cancellato: Il file {$this->percorsoTransito} non esiste più su Drive (probabilmente già processato).");
            $this->delete();
            return;
        }

        $jobLog->update(['output' => "File esiste su Drive, scaricamento temporaneo per elaborazione"]);

        // Scarica il file temporaneamente per elaborarlo con FPDI
        $contenuto = $disk->get($this->percorsoTransito);
        $nomeFileTempLocale = 'temp_pdf_' . uniqid() . '_' . $nomeFileOriginale;
        Storage::disk('local')->put($nomeFileTempLocale, $contenuto);
        $percorsoAssolutoFile = storage_path('app/' . $nomeFileTempLocale);

        $cartellaOutputLocale = 'quality_pdf/temp/';
        $cartellaArchivioDrive = 'DDT/archivio/';

        try {
            // --- PASSO 1: CHIAMATA ALL'API DI GEMINI ---
            $jobLog->update(['output' => "Chiamata a Gemini in corso..."]);
            $risultatoGemini = $this->chiediAGemini($percorsoAssolutoFile);

            if (!$risultatoGemini || $risultatoGemini === 'NON TROVATO') {
                $jobLog->update([
                    'status' => 'success',
                    'finished_at' => now(),
                    'output' => "Gemini non ha trovato corrispondenze, file archiviato come non riconosciuto",
                ]);
                Log::warning("Gemini non ha trovato corrispondenze per il file: {$nomeFileOriginale}");
                // Sposta il file su Drive nella cartella archivio
                $disk->move($this->percorsoTransito, $cartellaArchivioDrive . 'non_riconosciuti_' . $nomeFileOriginale);
                // Pulisci file temporaneo locale
                Storage::disk('local')->delete($nomeFileTempLocale);
                return;
            }

            $jobLog->update(['output' => "Gemini ha trovato " . count($risultatoGemini['documenti_validi'] ?? []) . " documenti validi"]);

            //Log::info("[ProcessQualityPdf] Risposta Gemini: " . json_encode($risultatoGemini));

            // --- PASSO 2: DIVISIONE DEL PDF ---
            $allSavedSuccessfully = true;
            $documentiSalvatiCount = 0;

            // Sicurezza: rimuovi dalle pagine_scartate qualsiasi pagina già presente in documenti_validi
            if (!empty($risultatoGemini['pagine_scartate']) && !empty($risultatoGemini['documenti_validi'])) {
                $pagineValide = array_column($risultatoGemini['documenti_validi'], 'pagina');
                $risultatoGemini['pagine_scartate'] = array_values(
                    array_filter($risultatoGemini['pagine_scartate'], fn($p) => !in_array($p, $pagineValide))
                );
            }

            // PARTE A: RAGGRUPPAMENTO DELLE PAGINE PER DDT E GENERAZIONE PDF
            if (!empty($risultatoGemini['documenti_validi'])) {
                $jobLog->update(['output' => "Elaborazione " . count($risultatoGemini['documenti_validi']) . " documenti validi"]);

                // Raggruppa le pagine per chiave DDT: pagine con stesso ddt+commessa formano un unico documento
                $gruppiDdt = [];
                foreach ($risultatoGemini['documenti_validi'] as $paginaDoc) {
                    // DDT con numerazione di transito 800xxx: il numero reale e' nel "Riferimento interno"
                    $ddtEstratto = (string) $paginaDoc['ddt'];
                    $ddtEffettivo = $ddtEstratto;
                    if (str_starts_with($ddtEstratto, '800')) {
                        if (!empty($paginaDoc['riferimento_interno'])) {
                            $ddtEffettivo = (string) $paginaDoc['riferimento_interno'];
                            Log::info("[ProcessQualityPdf] DDT {$ddtEstratto} -> uso riferimento interno {$ddtEffettivo}");
                        } else {
                            Log::warning("[ProcessQualityPdf] DDT {$ddtEstratto} senza riferimento interno leggibile: uso il numero originale");
                        }
                    }

                    $chiave = $paginaDoc['commessa'] . '_' . $ddtEffettivo;
                    if (!isset($gruppiDdt[$chiave])) {
                        $gruppiDdt[$chiave] = [
                            'commessa' => $paginaDoc['commessa'],
                            'ddt'      => $ddtEffettivo,
                            'pagine'   => [],
                        ];
                    }
                    $gruppiDdt[$chiave]['pagine'][] = $paginaDoc['pagina'];
                }

                foreach ($gruppiDdt as $gruppo) {
                    // Ordina le pagine per numero crescente
                    sort($gruppo['pagine']);

                    $pdfSingolo = new Fpdi();
                    $pdfSingolo->setSourceFile($percorsoAssolutoFile);

                    // Aggiunge tutte le pagine del documento (es. pag 1 e pag 2 se era "1/2")
                    foreach ($gruppo['pagine'] as $numPagina) {
                        $templateId = $pdfSingolo->importPage($numPagina);
                        $dimensioni = $pdfSingolo->getTemplateSize($templateId);
                        $pdfSingolo->AddPage($dimensioni['orientation'], [$dimensioni['width'], $dimensioni['height']]);
                        $pdfSingolo->useTemplate($templateId);
                    }

                    // Accoda le pagine scartate in fondo al file singolo
                    if (!empty($risultatoGemini['pagine_scartate'])) {
                        foreach ($risultatoGemini['pagine_scartate'] as $numPaginaScartata) {
                            $templateIdScartata = $pdfSingolo->importPage($numPaginaScartata);
                            $dimScartata = $pdfSingolo->getTemplateSize($templateIdScartata);
                            $pdfSingolo->AddPage($dimScartata['orientation'], [$dimScartata['width'], $dimScartata['height']]);
                            $pdfSingolo->useTemplate($templateIdScartata);
                        }
                    }

                    // Nome file: ddt.pdf (es: 5161234567.pdf)
                    $nomeFileValido = $gruppo['ddt'] . ".pdf";
                    $percorsoSalvataggioValido = storage_path('app/' . $cartellaOutputLocale . $nomeFileValido);

                    $pdfSingolo->Output('F', $percorsoSalvataggioValido);

                    $filePerDrive = new \Illuminate\Http\File($percorsoSalvataggioValido);

                    $workflow = WfOrder::where('commessa', $gruppo['commessa'])->where('tipologia', 1)->first();

                    if (!$workflow) {
                        // Sposta il file in DDT/pending_workflow in attesa che venga creata la commessa
                        $pendingFolder = 'DDT/pending_workflow/';
                        if (!$disk->exists($pendingFolder)) {
                            $disk->makeDirectory($pendingFolder);
                        }

                        // Nome con commessa embedded ({ddt}__{commessa}.pdf): permette alla
                        // dashboard di verificare se la commessa e' stata creata senza
                        // dover rianalizzare il PDF
                        $pendingFile = $pendingFolder . $gruppo['ddt'] . '__' . $gruppo['commessa'] . '.pdf';

                        // Salva/sovrascrive il file singolo in DDT/pending_workflow
                        $disk->put($pendingFile, file_get_contents($percorsoSalvataggioValido));
                        Storage::disk('local')->delete($cartellaOutputLocale . $nomeFileValido);

                        $jobLog->update(['output' => "Workflow non trovato per commessa: {$gruppo['commessa']}, file salvato in DDT/pending_workflow: {$pendingFile}"]);
                        Log::warning("Workflow non trovato per commessa: {$gruppo['commessa']}, file salvato in DDT/pending_workflow: {$pendingFile}");

                        // Invia notifica email
                        $this->sendMissingWorkflowNotification($gruppo['commessa'], $gruppo['ddt'], $nomeFileOriginale);

                        $documentiSalvatiCount++;
                        // Continua con il prossimo gruppo
                        continue;
                    }

                    // --- CONTROLLO DUPLICATI: se il DDT e' gia' registrato in WfDocument o presente su Drive, lo sostituiamo ---
                    $typologieDocuments = $workflow::$typologieDocuments;

                    $ddtEsistente = \App\Models\WfDocument::where('model', $workflow::$modelName)
                        ->where('model_id', $workflow->id)
                        ->where('nome_file', $nomeFileValido)
                        ->where('tipologia', $typologieDocuments['DDT'])
                        ->first();

                    $idFileSuDrive = $ddtEsistente ? null : GoogleDrive::search($workflow->folder_drive, 'google', 'file', $nomeFileValido);

                    if ($ddtEsistente || $idFileSuDrive) {
                        Log::info("[ProcessQualityPdf] Duplicato rilevato per {$nomeFileValido}: avvio sostituzione");

                        // 1. Elimina le DDC associate al DDT (tipologia 25, nome {ddt}_DDC_{lettera}.pdf)
                        $ddcAssociate = \App\Models\WfDocument::where('tipologia', $typologieDocuments['DDC'])
                            ->where('nome_file', 'LIKE', $gruppo['ddt'] . '[_]DDC[_]%')
                            ->get();

                        foreach ($ddcAssociate as $ddc) {
                            if (!empty($ddc->id_file_drive) && $ddc->id_file_drive !== '0') {
                                GoogleDrive::delated($ddc->id_file_drive);
                            }
                            $ddc->delete();
                            Log::info("[ProcessQualityPdf] DDC eliminata: {$ddc->nome_file}");
                        }

                        $idVecchioDdt = null;
                        if ($ddtEsistente) {
                            $idVecchioDdt = $ddtEsistente->id;

                            // 2. Elimina le validazioni Qualita' collegate al DDT
                            \App\Models\WfDocumentValidation::where('wf_document_id', $idVecchioDdt)
                                ->where('reparto', 'Qualita')
                                ->delete();

                            // 3a. Elimina il vecchio DDT da Drive e da DB
                            if (!empty($ddtEsistente->id_file_drive) && $ddtEsistente->id_file_drive !== '0') {
                                GoogleDrive::delated($ddtEsistente->id_file_drive);
                            }
                            $ddtEsistente->delete();
                            Log::info("[ProcessQualityPdf] DDT precedente eliminato: {$nomeFileValido}");
                        } else {
                            // 3b. Duplicato solo su Drive: elimina il file trovato
                            GoogleDrive::delated($idFileSuDrive);
                            Log::info("[ProcessQualityPdf] File duplicato eliminato da Drive: {$nomeFileValido}");
                        }

                        // 4. Notifica la sostituzione del documento
                        $this->sendDdtReplacedNotification($gruppo['commessa'], $gruppo['ddt'], $nomeFileOriginale, $ddcAssociate->count());
                        $jobLog->update(['output' => "Duplicato rilevato per {$nomeFileValido}: documento sostituito"]);
                    }

                    $documentId = GoogleDrive::add_file($workflow->folder_drive, $nomeFileValido, $filePerDrive, true);
                    //Log::info("[ProcessQualityPdf] File caricato su Drive - Cartella: {$workflow->folder_drive} | File: {$nomeFileValido} | DocumentId: {$documentId}");

                    \App\Models\WfDocument::addDocument(
                        $workflow::$modelName,
                        $workflow->id,
                        $gruppo['commessa'],
                        $nomeFileValido,
                        $typologieDocuments['DDT'],
                        $documentId,
                        $workflow->id
                    );

                    // Ripunta eventuali validazioni di altri reparti (non Qualita') sul nuovo documento
                    if (!empty($idVecchioDdt)) {
                        $nuovoDocumento = \App\Models\WfDocument::where('id_file_drive', $documentId)->first();
                        if ($nuovoDocumento) {
                            \App\Models\WfDocumentValidation::where('wf_document_id', $idVecchioDdt)
                                ->update(['wf_document_id' => $nuovoDocumento->id]);
                        }
                    }

                    $documentiSalvatiCount++;
                    Storage::disk('local')->delete($cartellaOutputLocale . $nomeFileValido);
                    $jobLog->update(['output' => "Caricato DDT {$gruppo['ddt']} su Drive"]);
                }
            }

            // PARTE B: CREAZIONE DI UN UNICO PDF PER LE PAGINE SCARTATE (disattivabile via booleano)
            if ($this->generaPdfScartiSeparato && !empty($risultatoGemini['pagine_scartate'])) {
                $jobLog->update(['output' => "Creazione PDF scarti: " . count($risultatoGemini['pagine_scartate']) . " pagine"]);
                $pdfScartatiUnito = new Fpdi();
                $pdfScartatiUnito->setSourceFile($percorsoAssolutoFile);

                foreach ($risultatoGemini['pagine_scartate'] as $numPagina) {
                    $templateId = $pdfScartatiUnito->importPage($numPagina);
                    $dimensioni = $pdfScartatiUnito->getTemplateSize($templateId);

                    $pdfScartatiUnito->AddPage($dimensioni['orientation'], [$dimensioni['width'], $dimensioni['height']]);
                    $pdfScartatiUnito->useTemplate($templateId);
                }

                $nomeFileScarti = "scarti_" . pathinfo($nomeFileOriginale, PATHINFO_FILENAME) . "_unito.pdf";
                $percorsoSalvataggioScarti = storage_path('app/' . $cartellaOutputLocale . $nomeFileScarti);

                $pdfScartatiUnito->Output('F', $percorsoSalvataggioScarti);

                $commessaScarti = $risultatoGemini['documenti_validi'][0]['commessa'] ?? null;
                $workflow = $commessaScarti ? WfOrder::where('commessa', $commessaScarti)->where('tipologia',1)->first() : null;
                // 2. CARICAMENTO DEL FILE SCARTI SU GOOGLE DRIVE
                if ($workflow) {
                    $fileScartiPerDrive = new \Illuminate\Http\File($percorsoSalvataggioScarti);

                    $documentId = GoogleDrive::add_file($workflow->folder_drive, $nomeFileScarti, $fileScartiPerDrive, true);

                    $typologieDocuments = $workflow::$typologieDocuments;
                    \App\Models\WfDocument::addDocument(
                        $workflow::$modelName,
                        $workflow->id,
                        $commessaScarti,
                        $nomeFileScarti,
                        $typologieDocuments['Distinte'],
                        $documentId,
                        $workflow->id
                    );
                    $jobLog->update(['output' => "Caricato PDF scarti su Drive"]);
                    Storage::disk('local')->delete($cartellaOutputLocale . $nomeFileScarti);
                } else {
                    $jobLog->update(['output' => "Nessun workflow trovato per le pagine scartate"]);
                    Log::warning("Nessun workflow trovato per le pagine scartate, file: {$nomeFileScarti}");
                    Storage::disk('local')->delete($cartellaOutputLocale . $nomeFileScarti);
                }
            }

            // --- PASSO 3: ARCHIVIAZIONE DEL FILE ORIGINALE SU DRIVE (SOLO se TUTTI i documenti sono stati elaborati e salvati con successo) ---
            if ($allSavedSuccessfully && $documentiSalvatiCount > 0) {
                $cartellaProcessati = $cartellaArchivioDrive . 'processed/';
                if (!$disk->exists($cartellaProcessati)) {
                    $disk->makeDirectory($cartellaProcessati);
                }
                // Timestamp per evitare collisioni di nomi su Drive
                $destinazione = $cartellaProcessati . now()->format('Ymd_His') . '_' . $nomeFileOriginale;
                $disk->move($this->percorsoTransito, $destinazione);
                Log::info("[ProcessQualityPdf] File originale archiviato in processati: {$destinazione}");
            } else {
                Log::warning("[ProcessQualityPdf] File originale CONSERVATO su Drive per sicurezza: {$this->percorsoTransito}");
            }
            
            // Pulisci file temporaneo locale
            Storage::disk('local')->delete($nomeFileTempLocale);
            
            $jobLog->update([
                'status' => 'success',
                'finished_at' => now(),
                'output' => "Job completato per il file: {$nomeFileOriginale} (Documenti salvati: {$documentiSalvatiCount})",
            ]);
            //Log::info("Job completato con successo per il file: {$nomeFileOriginale}");

        } catch (\Exception $e) {
            // Pulisci file temporaneo locale in caso di errore
            if (isset($nomeFileTempLocale)) {
                Storage::disk('local')->delete($nomeFileTempLocale);
            }
            
            $jobLog->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_message' => $e->getMessage(),
            ]);
            Log::error("Errore nel Job sul file {$nomeFileOriginale}: " . $e->getMessage());
            // Rilancia l'eccezione per far capire a Laravel che il job è fallito e va riprovato (fino a 3 volte)
            throw $e;
        }
    }

    /**
     * Invia notifica email quando un DDT gia' presente viene sostituito
     */
    private function sendDdtReplacedNotification($commessa, $ddt, $nomeFileOriginale, $ddcEliminate = 0)
    {
        try {
            $users = \App\Models\Utility::users_notify(['qt_ddt_sostituito']);

            if (empty($users)) {
                Log::warning("Nessun utente configurato per notifica qt_ddt_sostituito");
                return;
            }

            $oggetto = "DDT sostituito - Commessa: {$commessa}";
            $content = "Il sistema ha sostituito un documento DDT gia' presente:<br><br>";
            $content .= "<strong>Commessa:</strong> {$commessa}<br>";
            $content .= "<strong>DDT:</strong> {$ddt}<br>";
            $content .= "<strong>File origine:</strong> {$nomeFileOriginale}<br>";
            if ($ddcEliminate > 0) {
                $content .= "<strong>DDC eliminate:</strong> {$ddcEliminate}<br>";
            }
            $content .= "<strong>Data:</strong> " . now()->format('d/m/Y H:i:s') . "<br><br>";
            $content .= "Il documento precedente, le DDC associate e le validazioni Qualita' sono stati eliminati e sostituiti con la nuova versione.";

            \Illuminate\Support\Facades\Mail::send('emails/email_white', compact('content'), function ($message) use ($users, $oggetto) {
                $message->to($users)->subject($oggetto);
            });

            Log::info("[ProcessQualityPdf] Notifica inviata per DDT sostituito - Commessa: {$commessa}");
        } catch (\Exception $e) {
            Log::error("Errore nell'invio notifica per DDT sostituito: " . $e->getMessage());
        }
    }

    /**
     * Invia notifica email quando workflow non trovato
     */
    private function sendMissingWorkflowNotification($commessa, $ddt, $nomeFileOriginale)
    {
        try {
            $users = \App\Models\Utility::users_notify(['qt_workflow_non_trovato']);

            if (empty($users)) {
                Log::warning("Nessun utente configurato per notifica qt_workflow_non_trovato");
                return;
            }

            $oggetto = "Workflow non trovato - Commessa: {$commessa}";
            $content = "Il sistema ha rilevato un documento DDT con workflow non trovato:<br><br>";
            $content .= "<strong>Commessa:</strong> {$commessa}<br>";
            $content .= "<strong>DDT:</strong> {$ddt}<br>";
            $content .= "<strong>File originale:</strong> {$nomeFileOriginale}<br>";
            $content .= "<strong>Data:</strong> " . now()->format('d/m/Y H:i:s') . "<br><br>";
            $content .= "Il file è stato spostato nella cartella pending per un successivo retry.";

            \Illuminate\Support\Facades\Mail::send('emails/email_white', compact('content'), function ($message) use ($users, $oggetto) {
                $message->to($users)->subject($oggetto);
            });

            Log::info("Notifica email inviata per workflow non trovato - Commessa: {$commessa}");
        } catch (\Exception $e) {
            Log::error("Errore nell'invio notifica email per workflow non trovato: " . $e->getMessage());
        }
    }

    /**
     * Logica di chiamata API effettiva a Gemini.
     */
    private function chiediAGemini($percorsoFile)
    {
        // Il tuo prompt strutturato
        $promptCommessa = 'Sei un assistente di estrazione dati strutturati. Analizza i documenti forniti seguendo queste istruzioni tassative:

1. **Filtro Pagine e Riconoscimento**:
   * Una pagina e considerata la PRIMA pagina di un documento valido se contiene la dicitura "DOCUMENTO DI TRASPORTO" (puo apparire anche come "DOCUMENTO DI TRASPORTO DPR" o varianti simili contenenti "DOCUMENTO DI TRASPORTO") insieme a un Numero di Commessa (10 cifre che inizia con 46, puo apparire anche come "Ns. odv", "Ns. ordine" o "Ns. ordine di vendita") e un Numero di DDT (10 cifre che inizia con 516, 517 o 800).
   * La paginazione puo apparire in vari formati: "1/2", "1/3", "Pag. 1 / 1", "Pag. 1/2", ecc. Estrai numeratore e denominatore da qualsiasi formato. Se non e presente alcuna indicazione di paginazione, usa 1 per entrambi i campi.
   * Se una pagina riporta paginazione con totale maggiore di 1 (es. "1/3" o "Pag. 1/3"), le pagine fisiche immediatamente successive nel file fanno parte dello STESSO documento DDT e devono essere incluse in "documenti_validi" con gli stessi ddt e commessa, anche se non ripetono la dicitura "DOCUMENTO DI TRASPORTO". Inseriscile con "pagina_corrente" progressivo (2, 3, ecc.).
   * Se una pagina ha paginazione "1/1" o "Pag. 1 / 1", il documento e composto da una sola pagina. Le pagine successive sono documenti separati o pagine scartate.
   * Una pagina e da scartare SOLO se non appartiene ad alcun documento DDT valido (ne come prima pagina, ne come pagina successiva di un documento multi-pagina).

2. **Formato della Risposta**:
   * Restituisci esclusivamente un oggetto JSON con due liste distinte strutturato esattamente cosi:
     {
       "documenti_validi": [
         {"pagina": 1, "commessa": "4612345678", "ddt": "5161234567", "riferimento_interno": null, "pagina_corrente": 1, "pagine_totali": 3},
         {"pagina": 2, "commessa": "4612345678", "ddt": "5161234567", "riferimento_interno": null, "pagina_corrente": 2, "pagine_totali": 3},
         {"pagina": 3, "commessa": "4612345678", "ddt": "5161234567", "riferimento_interno": null, "pagina_corrente": 3, "pagine_totali": 3},
         {"pagina": 4, "commessa": "4699999999", "ddt": "8009999999", "riferimento_interno": "5169999999", "pagina_corrente": 1, "pagine_totali": 1}
       ],
       "pagine_scartate": [5]
     }
   * "riferimento_interno": se il numero DDT inizia con 800, estrai il valore del campo "Riferimento interno" (o "Rif. interno") stampato nel documento: rappresenta il numero DDT reale. Se il DDT inizia con 516 o 517, oppure il campo non e presente/leggibile, usa null.
   * IMPORTANTE: una pagina non puo apparire sia in "documenti_validi" che in "pagine_scartate".
   * Se l\'intero file non contiene assolutamente nulla (nessun documento valido e nessuna pagina diversa), rispondi unicamente con la stringa: NON TROVATO.
   * Non includere i markdown del codice (no ```json o ```text), non aggiungere introduzioni, spiegazioni o testo di contorno. Sii totalmente sintetico.';

        // Inizializza il tuo servizio personalizzato
        $documentReaderService = new \App\Services\GeminiAiService(); // Assicurati che il namespace sia corretto

        // Esegui l'analisi del file passandogli il percorso assoluto sul server
        $rispostaRaw = $documentReaderService->analizzaFile(
            filePath: $percorsoFile,
            prompt: $promptCommessa,
            mimeType: 'application/pdf'
        );

        // Pulisci la risposta da eventuali spazi bianchi o ritorni a capo indesiderati
        $rispostaPulita = trim($rispostaRaw);

        // Se Gemini ha risposto esplicitamente "NON TROVATO", restituisci la stringa
        if ($rispostaPulita === 'NON TROVATO') {
            return 'NON TROVATO';
        }

        // Altrimenti proviamo a decodificare il JSON ricevuto
        $datiDecodificati = json_decode($rispostaPulita, true);

        // Se il JSON è valido, lo restituiamo al Job, altrimenti gestiamo l'errore di formattazione
        if (json_last_error() === JSON_ERROR_NONE) {
            return $datiDecodificati;
        }

        // Logga l'errore se Gemini risponde con un testo non JSON o formattato male
        \Illuminate\Support\Facades\Log::error("Gemini ha risposto con un formato invalido: " . $rispostaRaw);
        return 'NON TROVATO';
    }
}
