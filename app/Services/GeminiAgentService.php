<?php

namespace App\Services;

use App\Models\AiBusinessRule;
use App\Services\AiTools\ProductionDataTools;
use App\Services\SettingService;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class GeminiAgentService
{
    protected array $models = [
        'gemini-3.5-flash-lite',
        'gemini-3.8-flash',
        'gemini-3.1-flash-lite',
        'gemini-flash-latest',
    ];

    protected array $apiKeys = [];
    protected int $currentKeyIndex = 0;
    protected int $maxIterations = 6;

    public function __construct()
    {
        $settingService = new SettingService();
        $apiKeyValue = $settingService->get('gemini_api_key');

        if (is_array($apiKeyValue)) {
            $this->apiKeys = array_values(array_filter($apiKeyValue));
        } elseif (!empty($apiKeyValue)) {
            $this->apiKeys = [$apiKeyValue];
        }

        if (empty($this->apiKeys)) {
            $envKey = config('gemini.api_key');
            if (!empty($envKey)) {
                $this->apiKeys = [$envKey];
            }
        }
    }

    protected function sendWithRotation(array $payload, int $modelIndex = 0): ?array
    {
        if (empty($this->apiKeys)) {
            throw new Exception('Nessuna chiave API Gemini configurata nel sistema.');
        }

        $model = $this->models[$modelIndex] ?? $this->models[0];

        for ($i = 0; $i < count($this->apiKeys); $i++) {
            $key = $this->apiKeys[($this->currentKeyIndex + $i) % count($this->apiKeys)];
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$key}";

            try {
                $response = Http::timeout(45)
                    ->connectTimeout(10)
                    ->post($url, $payload);

                if ($response->successful()) {
                    $this->currentKeyIndex = ($this->currentKeyIndex + $i) % count($this->apiKeys);
                    return $response->json();
                }

                $status = $response->status();
                if ($status === 429 || $status === 503 || $status === 500) {
                    continue;
                }

                Log::warning("Gemini Agent API HTTP {$status}: " . $response->body());
            } catch (Throwable $e) {
                Log::warning("Gemini Agent API Connection Exception: " . $e->getMessage());
            }
        }

        if ($modelIndex + 1 < count($this->models)) {
            Log::info("Gemini Agent: fallback al modello successivo " . $this->models[$modelIndex + 1]);
            return $this->sendWithRotation($payload, $modelIndex + 1);
        }

        return null;
    }

    /**
     * Esegue il loop agente (ReAct) con Gemini:
     * - Invia messaggio utente + cronologia + dichiarazioni tool
     * - Se Gemini risponde richiedendo una o più chiamate di funzione (Function Calls):
     *   1. Notifica il client/callback dello step (es. "Consulto la produzione per la data X...")
     *   2. Esegue il tool in PHP
     *   3. Ritorna il risultato del tool a Gemini
     * - Ripete finché Gemini non formula la risposta finale testuale.
     *
     * @param array $history Cronologia dei messaggi [ ['role' => 'user'|'model', 'parts' => [['text' => ...]]] ]
     * @param callable|null $onStep Callback opzionale fn(string $type, array $data) per streaming degli step in UI
     * @return array ['reply' => string, 'steps' => array]
     */
    public function chatWithAgent(array $history, ?callable $onStep = null): array
    {
        @set_time_limit(180);

        $systemInstruction = [
            'parts' => [
                [
                    'text' => "Sei l'assistente IA esperto del sistema gestionale e MES di produzione MbTs.\n" .
                              "Data e ora attuali del server: " . now()->format('d/m/Y H:i') . ". Usa SEMPRE questa data per interpretare espressioni come 'oggi', 'ieri', 'mese scorso', 'questo anno' e per calcolare i parametri data dei tool.\n" .
                              "Hai accesso diretto a strumenti (tools) per interrogare il database aziendale GP (SQL Server), i dati di produzione, le velocità delle macchine e le spedizioni DDT.\n\n" .
                              "REGOLE COMPORTAMENTALI:\n" .
                              "1. Quando l'utente ti chiede dati specifici (ordini, commesse, quantità prodotte, velocità medie, stato ordini, spedizioni, fatturato mensile), NON inventare i dati: usa SEMPRE i tool a disposizione.\n" .
                              "2. Puoi eseguire chiamate multiple a strumenti se la richiesta richiede di confrontare più dati (es. confrontare quantità pianificata con DDT emessi).\n" .
                              "3. Formula risposte chiare, professionali e ben strutturate in lingua italiana, utilizzando elenchi puntati o tabelle Markdown quando opportuno per facilitare la lettura dei dati numerici.\n" .
                              "4. Se una ricerca non produce risultati, spiega cosa hai cercato e proponi come affinare la query (es. suggerisci di cercare con parte del codice o senza zeri iniziali).\n" .
                              "5. Ricorda che per le telemetrie e velocità macchine va sempre usato l'apposito tool basato su GpDatiMacchinaService.\n" .
                              "6. Hai a disposizione un numero limitato di interrogazioni: pianifica le ricerche con criterio. Se dopo 2-3 tentativi una ricerca non produce risultati utili, NON continuare a riprovare: concludi la risposta con i dati raccolti e spiega cosa non hai trovato.\n" .
                              "7. Per query su dati non coperti dai tool dedicati: usa PRIMA il tool schema_gp per scoprire i nomi reali di tabelle/colonne, POI query_sql_readonly. MAI inventare nomi di tabelle o colonne (i nomi in stile SAP tipo Codice_Articolo/Ragione_Sociale NON esistono su GP).\n" .
                              "   MAPPATURA CONNESSIONI (fondamentale):\n" .
                              "   - sqlsrv_root_gp = database GP completo: Ordini, Clienti, Prodotti, Produzione, Dettagli_sugli_ordini, Dettagli_Master, Risorse, Dipendenti, Fermi, Acd_Produzione_T (schede ACD con OEE), viste STL_* e SITUAZ_ART_*.\n" .
                              "   - sqlsrv_gp = SOLO tabelle sincronizzate AGG_*: AGG_MASTER_TMP, AGG_DETTAGLI_TMP, AGG_EXP_PRODUZIONE_TMP, AGG_EXP_PRODUZIONE_FABB_TMP, AGG_FABBISOGNI_TMP, AGG_GIACENZE, AGG_PRODOTTI_TMP, AGG_CLIENTI_TMP. Ordini/Clienti/Prodotti NON esistono su questa connessione.\n" .
                              "   - mysql = database applicativo MbTs (ora su SQL Server 'portale', dialetto T-SQL: usa TOP non LIMIT): tasks, task_areas, ehs_events, qt_conformitas (non conformita), it_assets, it_asset_assignments, pl_assets, pr_movements, work_statuses (consuntivi), work_status_heads, to_quotes, to_clients (preventivi), fi_goods_transit_* (merce in transito), wf_orders (approvazioni commesse), wf_documents (registro documenti archiviati su Google Drive: nome_file, tipologia, id_file_drive, model/model_id = entita collegata), wf_document_validations, ddt_spedizioni, hr_employees, hr_departments, hr_roles, hr_cost_centers, hr_trainings (catalogo corsi), hr_employee_training_professionals e hr_employee_training_mandatories (formazioni dei dipendenti).\n" .
                              "   - mysql_dipendenti = portale HR anagrafiche: employees, departments, designations, employee_shifts, pending_approvals.\n" .
                              "   - sqlsrv_fornitori = portale qualifica fornitori: suppliers, certifications, supplier_certifications, notice_suppliers, questionnaires.\n" .
                              "   - sqlsrv_teamsystem = presenze: timbrature, giustificazioni (assenze/permessi/missioni), risultati, turnazioni.\n" .
                              "8. Domande su dipendenti/timbrature/ferie/formazioni, fornitori/rating/certificazioni, non conformita, eventi sicurezza, giacenze/magazzino, asset IT/impianti, task/approvazioni, costi consuntivi/preventivi, merce in viaggio: usa SEMPRE il tool dedicato (dipendenti_e_presenze, fornitori_e_qualita, non_conformita_e_eventi, magazzino_giacenze_movimenti, asset_e_impianti, task_e_workflow, consuntivi_e_preventivi, merce_in_transito) prima di query_sql_readonly.\n" .
                              "   Se una query fallisce con 'Invalid object name' o 'Invalid column name': hai usato la connessione sbagliata o nomi inventati. Chiama schema_gp per verificare i nomi reali prima di riprovare.\n" .
                              "9. PRIMA di rispondere 'il dato non esiste', 'non e' registrato' o 'non ho accesso a quel servizio': se nessun tool dedicato copre la domanda, ESPLORA lo schema con schema_gp (parametro 'ricerca' con parole chiave tipo 'training','formazione','document','visit') su TUTTE le connessioni pertinenti, ispeziona le colonne candidate e interroga con query_sql_readonly. ATTENZIONE: i servizi esterni sono tracciati in tabelle locali (documenti Google Drive -> wf_documents.id_file_drive; timbrature TeamSystem -> sqlsrv_teamsystem; file formazioni -> path_drive). 'Non ho accesso' NON e' una risposta valida se il dato e' replicato in locale. Solo dopo questa esplorazione puoi dichiarare il dato assente, citando cosa hai cercato."
                ]
            ]
        ];

        // Regole business dinamiche: gestite da DB (tabella ai_business_rules),
        // modificabili dagli amministratori senza toccare il codice.
        $businessRules = AiBusinessRule::promptBlock();
        if ($businessRules !== '') {
            $systemInstruction['parts'][0]['text'] .=
                "\n10. REGOLE BUSINESS (definite dagli amministratori, hanno precedenza sulle regole generiche e sulla mappa connessioni): applicale SEMPRE quando la richiesta dell'utente corrisponde al nome o ai termini della regola.\n"
                . $businessRules;
        }

        $tools = [
            [
                'functionDeclarations' => ProductionDataTools::getToolDefinitions()
            ]
        ];

        $contents = $history;
        $executedSteps = [];
        $iteration = 0;

        while ($iteration < $this->maxIterations) {
            $iteration++;

            $payload = [
                'system_instruction' => $systemInstruction,
                'contents' => $contents,
                'tools' => $tools,
                'generationConfig' => [
                    'temperature' => 0.2,
                    'maxOutputTokens' => 2048,
                ]
            ];

            try {
                $data = $this->sendWithRotation($payload);

                if (!$data) {
                    return [
                        'reply' => "I server AI sono al momento saturi o tutte le chiavi sono in limite di quota. Riprova tra un istante.",
                        'steps' => $executedSteps
                    ];
                }

                $candidate = $data['candidates'][0] ?? null;

                if (!$candidate || !isset($candidate['content'])) {
                    return [
                        'reply' => "Non ho ottenuto una risposta valida dal modello.",
                        'steps' => $executedSteps
                    ];
                }

                $content = $candidate['content'];
                $parts = $content['parts'] ?? [];

                // Verifica se il modello ha generato function calls
                $functionCalls = [];
                $textParts = [];

                foreach ($parts as $part) {
                    if (isset($part['functionCall'])) {
                        $functionCalls[] = $part['functionCall'];
                    } elseif (isset($part['text'])) {
                        $textParts[] = $part['text'];
                    }
                }

                // Se non ci sono function calls, abbiamo la risposta finale
                if (empty($functionCalls)) {
                    $finalReply = implode("\n", $textParts);
                    return [
                        'reply' => $finalReply,
                        'steps' => $executedSteps
                    ];
                }

                // Aggiungiamo la risposta del modello con i functionCall alla conversazione
                $contents[] = [
                    'role' => 'model',
                    'parts' => $parts
                ];

                // Eseguiamo ogni tool richiesto da Gemini
                $toolResponseParts = [];

                foreach ($functionCalls as $call) {
                    $fnName = $call['name'];
                    $fnArgs = $call['args'] ?? [];

                    $stepInfo = [
                        'iteration' => $iteration,
                        'tool' => $fnName,
                        'arguments' => $fnArgs,
                        'timestamp' => now()->toIso8601String(),
                    ];

                    if ($onStep) {
                        $onStep('tool_start', $stepInfo);
                    }

                    // Esecuzione effettiva
                    $result = ProductionDataTools::executeTool($fnName, $fnArgs);

                    $stepInfo['result_summary'] = is_array($result) && isset($result['count']) 
                        ? "Trovati {$result['count']} record" 
                        : (isset($result['error']) ? "Errore: {$result['error']}" : "Completato con successo");

                    $executedSteps[] = $stepInfo;

                    if ($onStep) {
                        $onStep('tool_end', $stepInfo);
                    }

                    // Formattiamo la risposta per Gemini
                    $toolResponseParts[] = [
                        'functionResponse' => [
                            'name' => $fnName,
                            'response' => [
                                'content' => $result
                            ]
                        ]
                    ];
                }

                // Aggiungiamo il ruolo 'function' / 'user' contenente le risposte dei tool
                $contents[] = [
                    'role' => 'user',
                    'parts' => $toolResponseParts
                ];

            } catch (Throwable $e) {
                Log::error("Gemini Agent Loop Exception: " . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
                return [
                    'reply' => "Si è verificato un errore durante l'elaborazione dei dati: " . $e->getMessage(),
                    'steps' => $executedSteps
                ];
            }
        }

        // Limite iterazioni raggiunto: ultima chiamata SENZA tools per forzare
        // la sintesi dei dati raccolti finora.
        $contents[] = [
            'role' => 'user',
            'parts' => [[
                'text' => "Hai esaurito il numero massimo di interrogazioni ai dati. " .
                          "NON chiamare altri strumenti: riassumi in italiano tutte le informazioni " .
                          "raccolte finora e rispondi alla domanda dell'utente con ciò che hai trovato. " .
                          "Se non hai trovato i dati richiesti, spiega chiaramente cosa hai cercato e perché non è disponibile."
            ]]
        ];

        try {
            $data = $this->sendWithRotation([
                'system_instruction' => $systemInstruction,
                'contents' => $contents,
                'generationConfig' => [
                    'temperature' => 0.2,
                    'maxOutputTokens' => 2048,
                ]
            ]);

            $finalParts = $data['candidates'][0]['content']['parts'] ?? [];
            $finalTexts = [];

            foreach ($finalParts as $part) {
                if (isset($part['text'])) {
                    $finalTexts[] = $part['text'];
                }
            }

            if (!empty($finalTexts)) {
                return [
                    'reply' => implode("\n", $finalTexts),
                    'steps' => $executedSteps
                ];
            }
        } catch (Throwable $e) {
            Log::error("Gemini Agent Final Synthesis Exception: " . $e->getMessage());
        }

        return [
            'reply' => "Ho raggiunto il limite massimo di interrogazioni per questa richiesta senza poter generare una sintesi. Riprova con una domanda più specifica.",
            'steps' => $executedSteps
        ];
    }
}
