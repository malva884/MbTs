<?php

namespace App\Services\AiTools;

use App\Services\GpDatiMacchinaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProductionDataTools
{
    /**
     * Connessioni DB interrogabili dai tool/schema/query readonly.
     */
    private const CONNESSIONI_CONSENTITE = [
        'sqlsrv_gp', 'sqlsrv_root_gp', 'mysql', 'mysql_dipendenti',
        'sqlsrv_fornitori', 'sqlsrv_teamsystem',
    ];

    /**
     * Restituisce le definizioni dei tool in formato standard OpenAPI per Gemini function calling.
     */
    public static function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'cerca_ordini_e_commesse',
                'description' => 'Cerca ordini (OL), commesse, prodotti e clienti nel gestionale GP. Restituisce codice ordine, commessa, prodotto, quantità ordinata, unità di misura e cliente.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'query' => [
                            'type' => 'STRING',
                            'description' => 'Il termine di ricerca: numero ordine (es. 2600123), numero commessa (es. 26/0456), codice prodotto o parte del nome cliente.',
                        ],
                        'limit' => [
                            'type' => 'INTEGER',
                            'description' => 'Numero massimo di record da restituire (default 10, max 25).',
                        ],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'get_dettaglio_ordine',
                'description' => 'Recupera la struttura completa di un ordine di lavorazione (OL): testata, ciclo con fasi di lavorazione (lavorazione, specifica tecnica Nota4k, macchina, tempi ciclo, avanzamento quantità), fabbisogni materiali e lotti prodotti. Usa questo tool per "struttura ordine", "fasi di lavorazione", "ciclo", "distinta materiali" di un OL.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'codice_ordine' => [
                            'type' => 'STRING',
                            'description' => 'Il codice ordine OL esatto (es. "26001234" o "9400123").',
                        ],
                    ],
                    'required' => ['codice_ordine'],
                ],
            ],
            [
                'name' => 'riassunto_produzione_periodo',
                'description' => 'Estrae e aggrega i dati di produzione registrati (chilometri, fibre prodotte, macchine, tipologia cavo/lavorazione) in un intervallo di date.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'data_inizio' => [
                            'type' => 'STRING',
                            'description' => 'Data iniziale nel formato YYYY-MM-DD.',
                        ],
                        'data_fine' => [
                            'type' => 'STRING',
                            'description' => 'Data finale nel formato YYYY-MM-DD. Se omessa, usa la stessa data di data_inizio.',
                        ],
                        'lavorazione' => [
                            'type' => 'STRING',
                            'description' => 'Filtro lavorazione opzionale: "bu" (Buffering), "sz" (Strandatura SZ), "sf"/"ottico" (prodotti finiti fibra ottica), "mk" (microcondotto), "f"/"rame" (cavi in rame), "s", oppure vuoto per tutto.',
                        ],
                        'macchina' => [
                            'type' => 'STRING',
                            'description' => 'Filtro opzionale per modello macchina/linea (es. "SZ01", "BUF02").',
                        ],
                    ],
                    'required' => ['data_inizio'],
                ],
            ],
            [
                'name' => 'telemetria_macchine_e_velocita',
                'description' => 'Interroga i dati telemetrici 4.0 delle macchine (velocità media registrata, fermi macchina, registrazioni telemetriche) tramite GpDatiMacchinaService.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'data_inizio' => [
                            'type' => 'STRING',
                            'description' => 'Data inizio nel formato YYYY-MM-DD.',
                        ],
                        'data_fine' => [
                            'type' => 'STRING',
                            'description' => 'Data fine nel formato YYYY-MM-DD (opzionale).',
                        ],
                        'macchina' => [
                            'type' => 'STRING',
                            'description' => 'Nome/modello della macchina (opzionale).',
                        ],
                        'caratteristica' => [
                            'type' => 'STRING',
                            'description' => 'Caratteristica misurata (es. "Velocita", "Metri", "Temperatura"). Se omessa cerca le velocità.',
                        ],
                    ],
                    'required' => ['data_inizio'],
                ],
            ],
            [
                'name' => 'cerca_spedizioni_e_ddt',
                'description' => 'Cerca i DDT di spedizione registrati nel sistema MbTs per numero DDT, riferimento ordine, vettore o cliente di destinazione.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'query' => [
                            'type' => 'STRING',
                            'description' => 'Termine di ricerca: numero DDT, riferimento ordine / commessa, destinatario o vettore (es. SUSA, Palletways).',
                        ],
                        'data_da' => [
                            'type' => 'STRING',
                            'description' => 'Filtro data minima YYYY-MM-DD (opzionale).',
                        ],
                        'limit' => [
                            'type' => 'INTEGER',
                            'description' => 'Numero massimo di record (default 10).',
                        ],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'get_fatturato_mensile',
                'description' => 'Recupera il fatturato registrato nel sistema MbTs per un mese e anno specifici: totale fatturato, fatturato cavi in fibra ottica (OFC), cavi in rame (CC), km venduti e target di riferimento. Se anno/mese sono omessi restituisce gli ultimi mesi disponibili.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'anno' => [
                            'type' => 'INTEGER',
                            'description' => 'Anno di riferimento (es. 2026).',
                        ],
                        'mese' => [
                            'type' => 'INTEGER',
                            'description' => 'Mese di riferimento 1-12 (es. 11 per novembre).',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'cerca_lotto',
                'description' => 'Traccia un lotto su tutto il ciclo: anagrafica e provenienza fornitore (Lotto_Archivio), documenti bolla carico/scarico e cliente destinatario (Rintracciabilita_VS), dove è stato prodotto (LottoOUT), dove è stato consumato come materiale (LottoIN e fabbisogni) e giacenza a stock. Usa SEMPRE questo tool per domande di tracciabilità: "dove è stato usato il lotto X", "traccia lotto", "a chi è stato venduto il lotto", "da dove arriva il lotto".',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'lotto' => ['type' => 'STRING', 'description' => 'Codice lotto da tracciare, es. 2612200502'],
                    ],
                    'required' => ['lotto'],
                ],
            ],
            [
                'name' => 'dipendenti_e_presenze',
                'description' => 'Cerca dipendenti aziendali (anagrafica HR: nome, reparto, qualifica, email, data assunzione), presenze (timbrature badge, giustificazioni: assenze/permessi/ferie/missioni, risultati giornalieri TeamSystem) e formazioni (corsi professionali e obbligatori svolti/pianificati con scadenze). Usa per "dipendente X", "chi c\'è nel reparto", "timbrature", "assenze", "ferie", "permessi", "straordinari", "matricola", "formazioni", "corsi", "training".',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'ricerca' => ['type' => 'STRING', 'description' => 'Nome, cognome, email, reparto o employee_id del dipendente.'],
                        'matricola' => ['type' => 'STRING', 'description' => 'Matricola badge per timbrature/giustificazioni (tipicamente coincide con employee_id).'],
                        'data_inizio' => ['type' => 'STRING', 'description' => 'Inizio periodo presenze YYYY-MM-DD (default: 7 giorni fa).'],
                        'data_fine' => ['type' => 'STRING', 'description' => 'Fine periodo presenze YYYY-MM-DD (default: oggi).'],
                        'ambito' => ['type' => 'STRING', 'description' => '"dipendenti" (default), "presenze", "formazione" o "entrambi"/"tutto" per tutto.'],
                    ],
                ],
            ],
            [
                'name' => 'fornitori_e_qualita',
                'description' => 'Cerca i fornitori nel portale qualifiche: ragione sociale, rating qualità, qualificato/critico, certificazioni possedute (ISO ecc.) con scadenze e avvisi/non conformità inviati. Usa per "fornitore X", "rating fornitore", "certificazioni", "scadenza certificati", "fornitori qualificati".',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'ricerca' => ['type' => 'STRING', 'description' => 'Ragione sociale, codice SAP o email del fornitore.'],
                    ],
                    'required' => ['ricerca'],
                ],
            ],
            [
                'name' => 'non_conformita_e_eventi',
                'description' => 'Cerca non conformità di produzione (report NC: OL, bobina, difetto, macchina, stato, soluzione) e eventi EHS/sicurezza (infortuni, near miss, eventi con lesioni e giorni). Usa per "non conformità", "NC", "difetti", "infortuni", "near miss", "incidenti", "eventi sicurezza".',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'ricerca' => ['type' => 'STRING', 'description' => 'OL, bobina, difetto, nome dipendente o testo libero.'],
                        'tipo' => ['type' => 'STRING', 'description' => '"non_conformita", "ehs" o "entrambi" (default).'],
                        'data_inizio' => ['type' => 'STRING', 'description' => 'Filtro data minima YYYY-MM-DD.'],
                        'data_fine' => ['type' => 'STRING', 'description' => 'Filtro data massima YYYY-MM-DD.'],
                    ],
                ],
            ],
            [
                'name' => 'magazzino_giacenze_movimenti',
                'description' => 'Cerca giacenze a stock su GP (prodotto, lotto, quantità disponibile, UM) e movimenti di magazzino MbTs (carichi/scarichi/trasferimenti materiali con documento, lotto, quantità e importo). Usa per "giacenza", "stock", "quanto c\'è a magazzino", "movimenti magazzino", "carico", "scarico".',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'ricerca' => ['type' => 'STRING', 'description' => 'Codice prodotto, lotto, descrizione o documento materiale.'],
                        'ambito' => ['type' => 'STRING', 'description' => '"giacenze", "movimenti" o "entrambi" (default).'],
                    ],
                    'required' => ['ricerca'],
                ],
            ],
            [
                'name' => 'asset_e_impianti',
                'description' => 'Cerca asset aziendali: inventario IT (PC, monitor, device: tag, seriale, marca, modello, garanzia, assegnazione ai dipendenti) e asset/impianti su PL (workstation, stato, IP, AnyDesk, condizione). Usa per "asset", "pc assegnato a", "chi ha il portatile", "inventario IT", "impianti", "workstation".',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'ricerca' => ['type' => 'STRING', 'description' => 'Tag asset, seriale, modello, nome dipendente, hostname o IP.'],
                        'ambito' => ['type' => 'STRING', 'description' => '"it" (inventario IT), "impianti" (PL asset) o "entrambi" (default).'],
                    ],
                    'required' => ['ricerca'],
                ],
            ],
            [
                'name' => 'task_e_workflow',
                'description' => 'Cerca task/attività assegnate (codice, titolo, area, scadenza, stato avanzamento) e workflow di approvazione commesse (commessa, revisione, stato, data approvazione). Usa per "task", "attività", "task in scadenza", "commesse in approvazione", "workflow".',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'ricerca' => ['type' => 'STRING', 'description' => 'Codice/titolo task o numero commessa (vuoto = ultime attività).'],
                        'solo_aperti' => ['type' => 'BOOLEAN', 'description' => 'Se true mostra solo task non chiusi/completati.'],
                    ],
                ],
            ],
            [
                'name' => 'consuntivi_e_preventivi',
                'description' => 'Cerca consuntivi/costi di commessa dagli stati lavori (costo materiali, ore macchina, ore manodopera, costo totale per OL) e preventivi cavi emessi (numero, RDO, cliente, data). Usa per "costo commessa", "consuntivo", "quanto è costato l\'ordine", "preventivi", "RDO", "offerte cliente".',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'ordine' => ['type' => 'STRING', 'description' => 'Numero OL per il consuntivo (es. 90062949).'],
                        'ricerca' => ['type' => 'STRING', 'description' => 'Numero preventivo, RDO o cliente (per i preventivi).'],
                    ],
                ],
            ],
            [
                'name' => 'merce_in_transito',
                'description' => 'Cerca la merce in transito/spedita verso clienti (cliente, articolo, commessa, destinatario, quantità, valore, distanza km). Usa per "merce in viaggio", "transito", "spedizioni in corso", "cosa sta viaggiando verso il cliente X".',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'ricerca' => ['type' => 'STRING', 'description' => 'Cliente, articolo, commessa, destinatario o documento (vuoto = tutto il transito).'],
                        'anno' => ['type' => 'INTEGER', 'description' => 'Anno di riferimento (es. 2026).'],
                        'mese' => ['type' => 'INTEGER', 'description' => 'Mese di riferimento 1-12 (opzionale).'],
                    ],
                ],
            ],
            [
                'name' => 'schema_gp',
                'description' => 'Ispeziona lo schema di tutti i database aziendali: elenca tabelle e viste disponibili oppure le colonne di una tabella specifica. Usa SEMPRE questo tool PRIMA di scrivere query SQL con query_sql_readonly per scoprire i nomi reali di tabelle e colonne.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'connection' => [
                            'type' => 'STRING',
                            'description' => 'Connessione: "sqlsrv_root_gp" (GP completo: Produzione, Ordini, Clienti, Fermi), "sqlsrv_gp" (tabelle AGG_*), "mysql" (DB MbTs: task, NC, asset, magazzino, commesse), "mysql_dipendenti" (HR), "sqlsrv_fornitori" (qualifica fornitori), "sqlsrv_teamsystem" (timbrature). Default "sqlsrv_root_gp".',
                        ],
                        'ricerca' => [
                            'type' => 'STRING',
                            'description' => 'Filtra i nomi di tabelle/viste (es. "ordine", "produzione", "giacenza", "fermi").',
                        ],
                        'tabella' => [
                            'type' => 'STRING',
                            'description' => 'Nome di una tabella/vista specifica per elencarne tutte le colonne.',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'query_sql_readonly',
                'description' => 'Esegue una query SQL di sola lettura (SELECT) su GP o sul database locale per aggregazioni o incroci complessi non coperti dagli altri tool. Accetta RIGOROSAMENTE solo query SELECT con limitazione.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'connection' => [
                            'type' => 'STRING',
                            'description' => 'Connessione: "sqlsrv_gp", "sqlsrv_root_gp", "mysql", "mysql_dipendenti", "sqlsrv_fornitori", "sqlsrv_teamsystem" (default "sqlsrv_gp").',
                        ],
                        'sql' => [
                            'type' => 'STRING',
                            'description' => 'Query SQL SELECT valida. ATTENZIONE per SQL Server (GP, fornitori, teamsystem): TRY_CONVERT e TRY_CAST NON sono supportati. Per MySQL usa sintassi MySQL (LIMIT, backtick).',
                        ],
                    ],
                    'required' => ['sql'],
                ],
            ],
        ];
    }

    /**
     * Dispatcher per invocare il metodo corretto a partire dal nome del tool.
     */
    public static function executeTool(string $name, array $args): array
    {
        try {
            return match ($name) {
                'cerca_ordini_e_commesse' => self::cercaOrdiniECommesse($args),
                'get_dettaglio_ordine' => self::getDettaglioOrdine($args),
                'riassunto_produzione_periodo' => self::riassuntoProduzionePeriodo($args),
                'telemetria_macchine_e_velocita' => self::telemetriaMacchineEVelocita($args),
                'cerca_spedizioni_e_ddt' => self::cercaSpedizioniEDdt($args),
                'get_fatturato_mensile' => self::getFatturatoMensile($args),
                'cerca_lotto' => self::cercaLotto($args),
                'dipendenti_e_presenze' => self::dipendentiEPresenze($args),
                'fornitori_e_qualita' => self::fornitoriEQualita($args),
                'non_conformita_e_eventi' => self::nonConformitaEEventi($args),
                'magazzino_giacenze_movimenti' => self::magazzinoGiacenzeMovimenti($args),
                'asset_e_impianti' => self::assetEImpianti($args),
                'task_e_workflow' => self::taskEWorkflow($args),
                'consuntivi_e_preventivi' => self::consuntiviEPreventivi($args),
                'merce_in_transito' => self::merceInTransito($args),
                'schema_gp' => self::schemaGp($args),
                'query_sql_readonly' => self::querySqlReadonly($args),
                default => ['error' => "Strumento '{$name}' sconosciuto."],
            };
        } catch (Throwable $e) {
            Log::error("Errore esecuzione tool {$name}: " . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return [
                'error' => "Errore durante l'esecuzione del tool {$name}: " . $e->getMessage(),
            ];
        }
    }

    private static function cercaOrdiniECommesse(array $args): array
    {
        $query = trim($args['query'] ?? '');
        $limit = min((int) ($args['limit'] ?? 10), 25);

        if (empty($query)) {
            return ['error' => 'Query di ricerca vuota.'];
        }

        $records = DB::connection('sqlsrv_gp')
            ->table('AGG_MASTER_TMP as M')
            ->leftJoin('AGG_PRODOTTI_TMP as P', 'P.cdProdotto', '=', 'M.cdProdotto')
            ->leftJoin('AGG_CLIENTI_TMP as C', 'C.cdCliente', '=', DB::raw("RIGHT('0000000000' + CAST(M.cdCliente AS varchar(10)), 10)"))
            ->select(
                'M.cdOrdine as ordine_ol',
                'M.Commessa as commessa',
                'M.cdProdotto as codice_prodotto',
                'P.dsProdotto as descrizione_prodotto',
                'M.QtaOrdinata as quantita_ordinata',
                'M.cdUM as unita_misura',
                'M.dataInserimento as data_inserimento',
                'C.dsCliente as cliente'
            )
            ->where(function ($q) use ($query) {
                $q->where('M.cdOrdine', 'LIKE', '%' . $query . '%')
                    ->orWhere('M.Commessa', 'LIKE', '%' . $query . '%')
                    ->orWhere('M.cdProdotto', 'LIKE', '%' . $query . '%')
                    ->orWhere('C.dsCliente', 'LIKE', '%' . $query . '%');
            })
            ->limit($limit)
            ->get();

        return [
            'count' => $records->count(),
            'records' => $records->toArray(),
        ];
    }

    private static function getDettaglioOrdine(array $args): array
    {
        $codice = trim($args['codice_ordine'] ?? '');
        if (empty($codice)) {
            return ['error' => 'Codice ordine mancante.'];
        }

        // Testata da AGG_MASTER_TMP
        $master = DB::connection('sqlsrv_gp')
            ->table('AGG_MASTER_TMP as M')
            ->leftJoin('AGG_PRODOTTI_TMP as P', 'P.cdProdotto', '=', 'M.cdProdotto')
            ->leftJoin('AGG_CLIENTI_TMP as C', 'C.cdCliente', '=', DB::raw("RIGHT('0000000000' + CAST(M.cdCliente AS varchar(10)), 10)"))
            ->select(
                'M.cdOrdine', 'M.Commessa', 'M.cdProdotto', 'P.dsProdotto',
                'M.QtaOrdinata', 'M.cdUM', 'M.dataInserimento', 'C.dsCliente as cliente'
            )
            ->where('M.cdOrdine', $codice)
            ->orWhere('M.cdOrdine', ltrim($codice, '0'))
            ->first();

        // Fasi / ciclo di lavorazione e avanzamento da AGG_DETTAGLI_TMP
        // (dsLavorazione + Nota4k contengono la specifica tecnica = struttura dell'ordine)
        $dettagli = DB::connection('sqlsrv_gp')
            ->table('AGG_DETTAGLI_TMP')
            ->select(
                'numFase', 'cdCentro', 'dsLavorazione', 'ControlKey',
                'QtaOrdinata', 'QtaResidua', 'TMCiclo', 'TMUomo',
                'Conduttori', 'FK_Risorsa', 'Nota4k'
            )
            ->where('cdOrdine', $codice)
            ->orWhere('cdOrdine', ltrim($codice, '0'))
            ->orderBy('numFase', 'asc')
            ->get();

        // Fabbisogni materiali impegnati dall'ordine
        $fabbisogni = DB::connection('sqlsrv_gp')
            ->table('AGG_FABBISOGNI_TMP as F')
            ->leftJoin('AGG_PRODOTTI_TMP as P', 'P.cdProdotto', '=', 'F.cdProdotto')
            ->select('F.cdProdotto', 'P.dsProdotto', 'F.cdUM', 'F.CoeffImpegno', 'F.QtaTotImpegno', 'F.FaseImpegno')
            ->where('F.cdOrdine', $codice)
            ->orWhere('F.cdOrdine', ltrim($codice, '0'))
            ->orderBy('F.FaseImpegno', 'asc')
            ->limit(100)
            ->get();

        // Produzione effettiva registrata
        $prodEffettiva = DB::connection('sqlsrv_gp')
            ->table('AGG_EXP_PRODUZIONE_TMP')
            ->select('IDProduzione', 'Fase', 'Risorsa', 'quantita', 'LottoOUT', 'DataMov', 'TempoLavorato')
            ->where('Ordine', $codice)
            ->orWhere('Ordine', ltrim($codice, '0'))
            ->orderBy('DataMov', 'desc')
            ->limit(20)
            ->get();

        $connRoot = DB::connection('sqlsrv_root_gp');

        // Nome macchina per fase: FK_Risorsa = Risorse.IDRisorsa
        $risIds = $dettagli->pluck('FK_Risorsa')
            ->map(fn($v) => (int) $v)->filter()->unique()->values();
        $risMap = $risIds->isEmpty() ? collect()
            : $connRoot->table('Risorse')
                ->select('IDRisorsa', 'Modello')
                ->whereIn('IDRisorsa', $risIds->all())
                ->get()->keyBy('IDRisorsa');

        $fasi = $dettagli->map(function ($d) use ($risMap) {
            $arr = (array) $d;
            $arr['Macchina'] = $risMap->get((int) $arr['FK_Risorsa'])->Modello ?? null;
            $arr['QtaProdotta'] = round((float) $arr['QtaOrdinata'] - (float) $arr['QtaResidua'], 5);
            $arr['fase_completata'] = (float) $arr['QtaResidua'] <= 0;
            return $arr;
        })->toArray();

        // Nome macchina per lotti: IDProduzione -> Produzione.IDRis -> Risorse.Modello
        $macchineLotti = self::macchineDaProduzioni($prodEffettiva->pluck('IDProduzione'), $connRoot);
        $lotti = $prodEffettiva->map(function ($r) use ($macchineLotti) {
            $arr = (array) $r;
            $arr['Macchina'] = $macchineLotti->get((int) $arr['IDProduzione']);
            $arr['Risorsa'] = trim((string) $arr['Risorsa']);
            return $arr;
        })->toArray();

        return [
            'ordine' => $master,
            'fasi_ciclo' => $fasi,
            'fabbisogni' => $fabbisogni->toArray(),
            'lotti_prodotti' => $lotti,
            'legenda' => [
                'fasi_ciclo' => 'Ciclo di lavorazione: numFase, dsLavorazione (lavorazione), Nota4k (specifica tecnica completa = struttura prodotto), Macchina, QtaOrdinata/Residua/Prodotta, TMCiclo/TMUomo (tempi), ControlKey',
                'fabbisogni' => 'Materiali impegnati dall\'ordine: cdProdotto, QtaTotImpegno, CoeffImpegno (qta per unità prodotta), FaseImpegno = fase che lo consuma',
                'lotti_prodotti' => 'Lotti (LottoOUT) prodotti dall\'ordine con macchina, quantità e date di lavorazione',
            ],
        ];
    }

    private static function riassuntoProduzionePeriodo(array $args): array
    {
        $dataInizio = $args['data_inizio'] ?? date('Y-m-d');
        $dataFine = $args['data_fine'] ?? $dataInizio;
        $lavorazione = $args['lavorazione'] ?? null;
        $macchina = $args['macchina'] ?? null;

        $query = DB::connection('sqlsrv_root_gp')
            ->table('Produzione as PRD')
            ->select(
                DB::raw("CONVERT(VARCHAR(10), PRD.DataOraInizio, 120) AS Giorno"),
                'R.Modello AS Macchina',
                'P.NomeProdotto AS Prodotto',
                'P.DescrizioneProdotto',
                'P.Conversione12 As NumeroFibre',
                'UM.UM AS UM',
                DB::raw("SUM(CASE WHEN UM.UM = 'km' THEN PRD.#Cicli ELSE PRD.#Cicli/1000 END) as QuantitaKm"),
                DB::raw("COUNT(PRD.IDProduzione) as NumeroLanci"),
                DB::raw("SUM(PRD.#Cicli * P.Conversione12) as FibreTotaliKm")
            )
            ->join('Dettagli_sugli_ordini as DSO', 'DSO.IDDettagliOrdini', '=', 'PRD.IDDettOrd')
            ->join('Dettagli_Master as DM', 'DM.idMaster', '=', 'DSO.IDMaster')
            ->join('Prodotti as P', 'P.IDProdotto', '=', 'PRD.IDArticolo')
            ->join('UM', 'UM.IDUM', '=', 'DSO.IDUM')
            ->join('Risorse as R', 'R.IDRisorsa', '=', 'PRD.IDRis')
            ->join('GP_NX_AGG.dbo.AGG_PRODOTTI_TMP AS ProdNuovi', 'ProdNuovi.cdProdotto', '=', 'P.NomeProdotto')
            ->join('GP_NX_AGG.dbo.AGG_DETTAGLI_TMP AS DT1', function ($join) {
                $join->on('DT1.cdOrdine', '=', DB::raw("REPLACE(DM.NRigaOrd, '00009', '9')"))
                    ->on('DSO.CodPrel', '=', 'DT1.numFase');
            })
            ->whereBetween('PRD.DataOraInizio', [$dataInizio . ' 00:00:00.000', $dataFine . ' 23:59:59.997'])
            ->whereIn('DT1.ControlKey', ['PP03', 'ZP03'])
            ->where('PRD.Confermato', 1)
            ->where('PRD.Significativo', 1)
            ->where('PRD.IdSchedaPrdOrdineAcc', 0)
            ->where('PRD.#Cicli', '>', 0);

        if (!empty($macchina)) {
            $query->where('R.Modello', 'LIKE', '%' . $macchina . '%');
        }

        if (!empty($lavorazione)) {
            // Stessa logica di Gp::totaleDatiProduzione / bi_produzione
            $query->where(function ($q) use ($lavorazione) {
                switch (strtolower($lavorazione)) {
                    case 'bu':
                        $q->where('P.NomeProdotto', 'LIKE', 'BUF%');
                        break;
                    case 'sz':
                        $q->where('P.NomeProdotto', 'LIKE', 'SZ%');
                        break;
                    case 'sf':
                    case 'ottico':
                        $q->where(function ($sub) {
                            $sub->where('PRD.DataOraInizio', '>', '2026-10-31')
                                ->orWhere(function ($sub2) {
                                    $sub2->where('PRD.DataOraInizio', '<=', '2026-10-31')
                                        ->where('P.NomeProdotto', 'NOT LIKE', 'SFSPB1C0001%');
                                });
                        });
                        $q->where('P.NomeProdotto', 'LIKE', 'SF%')->orWhere('P.NomeProdotto', 'LIKE', 'FC%');
                        $q->where('DM.NRigaOrd', 'NOT LIKE', '94%');
                        break;
                    case 'mk':
                        $q->where('P.NomeProdotto', 'LIKE', 'FC%');
                        $q->where('DM.NRigaOrd', 'LIKE', '94%');
                        break;
                    case 'f':
                    case 'rame':
                        foreach (['F1','F2','F3','F4','F5','F6','F7','F9'] as $i => $p) {
                            $i === 0
                                ? $q->where('P.NomeProdotto', 'LIKE', $p . '%')
                                : $q->orWhere('P.NomeProdotto', 'LIKE', $p . '%');
                        }
                        break;
                    case 's':
                        for ($i = 1; $i <= 9; $i++) {
                            $i === 1
                                ? $q->where('P.NomeProdotto', 'LIKE', "S{$i}%")
                                : $q->orWhere('P.NomeProdotto', 'LIKE', "S{$i}%");
                        }
                        break;
                }
            });
        }

        // Totali calcolati sull'intero set filtrato (NON solo sulle 50 righe di dettaglio)
        $totals = (clone $query)
            ->select(
                DB::raw("SUM(CASE WHEN UM.UM = 'km' THEN PRD.#Cicli ELSE PRD.#Cicli/1000 END) AS TotKm"),
                DB::raw("SUM(PRD.#Cicli * P.Conversione12) AS TotFibreKm")
            )
            ->first();

        $results = $query->groupBy(
            DB::raw("CONVERT(VARCHAR(10), PRD.DataOraInizio, 120)"),
            'R.Modello',
            'P.NomeProdotto',
            'P.DescrizioneProdotto',
            'P.Conversione12',
            'UM.UM'
        )->orderBy('Giorno', 'desc')->limit(50)->get();

        $totKm = $totals->TotKm ?? 0;
        $totFibreKm = $totals->TotFibreKm ?? 0;

        return [
            'periodo' => ['da' => $dataInizio, 'a' => $dataFine],
            'totale_km' => round((float) $totKm, 2),
            'totale_fibre_km' => round((float) $totFibreKm, 2),
            'dettaglio_righe' => $results->toArray(),
        ];
    }

    private static function telemetriaMacchineEVelocita(array $args): array
    {
        $dataInizio = $args['data_inizio'] ?? date('Y-m-d');
        $dataFine = $args['data_fine'] ?? $dataInizio;
        $macchina = $args['macchina'] ?? null;
        $caratteristica = $args['caratteristica'] ?? null;

        // Si usa sempre GpDatiMacchinaService per evitare SQLSTATE 22003
        $builder = GpDatiMacchinaService::query()
            ->whereBetween('DataRegistrazione', [$dataInizio . ' 00:00:00', $dataFine . ' 23:59:59']);

        if (!empty($macchina)) {
            $builder->where('Macchina', 'LIKE', '%' . $macchina . '%');
        }

        if (!empty($caratteristica)) {
            $builder->where('Caratteristica', 'LIKE', '%' . $caratteristica . '%');
        }

        $dati = $builder
            ->select(
                'Macchina',
                'Caratteristica',
                DB::raw('COUNT(*) as campioni'),
                DB::raw('AVG(CAST(ValoreRegistrato AS FLOAT)) as media_valore'),
                DB::raw('MIN(CAST(ValoreRegistrato AS FLOAT)) as min_valore'),
                DB::raw('MAX(CAST(ValoreRegistrato AS FLOAT)) as max_valore')
            )
            ->groupBy('Macchina', 'Caratteristica')
            ->get();

        return [
            'periodo' => ['da' => $dataInizio, 'a' => $dataFine],
            'metriche_macchine' => $dati->toArray(),
        ];
    }

    private static function cercaSpedizioniEDdt(array $args): array
    {
        $query = trim($args['query'] ?? '');
        $dataDa = $args['data_da'] ?? null;
        $limit = min((int) ($args['limit'] ?? 10), 30);

        $q = DB::table('ddt_spedizioni')
            ->select(
                'numero_ddt', 'data_ddt', 'riferimento_interno', 'ns_ovd',
                'n_colli', 'peso_lordo_kg', 'vettore', 'destinazione_nome',
                'destinazione_provincia', 'status', 'costo_spedizione'
            );

        if (!empty($query)) {
            $q->where(function ($sub) use ($query) {
                $sub->where('numero_ddt', 'LIKE', '%' . $query . '%')
                    ->orWhere('riferimento_interno', 'LIKE', '%' . $query . '%')
                    ->orWhere('ns_ovd', 'LIKE', '%' . $query . '%')
                    ->orWhere('destinazione_nome', 'LIKE', '%' . $query . '%')
                    ->orWhere('vettore', 'LIKE', '%' . $query . '%');
            });
        }

        if (!empty($dataDa)) {
            $q->where('data_ddt', '>=', $dataDa);
        }

        $records = $q->orderBy('data_ddt', 'desc')->limit($limit)->get();

        return [
            'count' => $records->count(),
            'ddt' => $records->toArray(),
        ];
    }

    private static function getFatturatoMensile(array $args): array
    {
        $anno = isset($args['anno']) ? (int) $args['anno'] : null;
        $mese = isset($args['mese']) ? (int) $args['mese'] : null;

        $query = DB::table('fi_turnover_heads')
            ->select(
                'anno', 'mese',
                'totale_fatturato', 'value_ofc', 'value_cc',
                'value_fkm_ofc', 'value_ckm_ofc', 'value_ckm_cc',
                'target_ofc', 'target_cc', 'target_fkm',
                'target_ofc_ckm', 'target_ckm_cc',
                'storege', 'calcolato', 'created_at'
            )
            ->orderBy('created_at', 'desc');

        if ($anno !== null) {
            $query->where('anno', $anno);
        }
        if ($mese !== null) {
            $query->where('mese', $mese);
        }

        // Mese specifico: prende il record più recente (le re-importazioni creano nuove testate)
        if ($anno !== null && $mese !== null) {
            $head = $query->first();

            if (!$head) {
                return [
                    'error' => "Nessun fatturato registrato per {$mese}/{$anno}. Il report mensile potrebbe non essere stato ancora importato nel sistema.",
                ];
            }

            return [
                'periodo' => "{$head->mese}/{$head->anno}",
                'fatturato' => $head,
                'legenda' => [
                    'totale_fatturato' => 'Fatturato totale (€) = value_ofc + value_cc',
                    'value_ofc' => 'Fatturato cavi in fibra ottica OFC (€)',
                    'value_cc' => 'Fatturato cavi in rame CC (€)',
                    'value_fkm_ofc' => 'Km di fibra ottica venduti',
                    'value_ckm_ofc' => 'Km di cavo ottico venduti',
                    'value_ckm_cc' => 'Km di cavo in rame venduti',
                    'target_*' => 'Obiettivi/target impostati per il mese',
                    'storege' => 'Valore a stock/magazzino del mese (€)',
                ],
            ];
        }

        $records = $query->limit(24)->get();

        if ($records->isEmpty()) {
            return ['error' => 'Nessun record di fatturato trovato in fi_turnover_heads.'];
        }

        return [
            'count' => $records->count(),
            'fatturato_mensile' => $records->toArray(),
            'nota' => 'Per un mese specifico fornire anno e mese. I record più recenti per lo stesso mese sono le re-importazioni più aggiornate.',
        ];
    }

    private static function cercaLotto(array $args): array
    {
        $lotto = trim($args['lotto'] ?? '');
        if ($lotto === '') {
            return ['error' => 'Parametro lotto mancante.'];
        }

        $like = "%{$lotto}%";
        $conn = DB::connection('sqlsrv_gp');

        // 1. Dove il lotto è stato PRODOTTO (LottoOUT)
        $prodotto = $conn->table('AGG_EXP_PRODUZIONE_TMP')
            ->select('IDProduzione', 'Ordine', 'Fase', 'DataMov', 'Risorsa', 'Plant', 'quantita', 'OperatorCode')
            ->where('LottoOUT', 'LIKE', $like)
            ->orderBy('DataMov', 'desc')->limit(50)->get();

        // 2. Dove il lotto è stato CONSUMATO come input (LottoIN)
        $consumato = $conn->table('AGG_EXP_PRODUZIONE_TMP')
            ->select('IDProduzione', 'Ordine', 'Fase', 'DataMov', 'Risorsa', 'quantita', 'LottoOUT as lotto_prodotto_risultante')
            ->where('LottoIN', 'LIKE', $like)
            ->orderBy('DataMov', 'desc')->limit(50)->get();

        // 3. Fabbisogni / consumi di materiale registrati sul lotto
        $fabb = $conn->table('AGG_EXP_PRODUZIONE_FABB_TMP as F')
            ->leftJoin('AGG_PRODOTTI_TMP as P', 'P.cdProdotto', '=', 'F.cdProdotto')
            ->select('F.Ordine', 'F.Fase', 'F.cdProdotto', 'P.dsProdotto', 'F.Qta', 'F.Consumo', 'F.QtaProdotta')
            ->where('F.cdLotto', 'LIKE', $like)
            ->limit(50)->get();

        // 4. Giacenza attuale a stock
        $giacenze = $conn->table('AGG_GIACENZE as G')
            ->leftJoin('AGG_PRODOTTI_TMP as P', 'P.cdProdotto', '=', 'G.cdProdotto')
            ->select('G.cdProdotto', 'P.dsProdotto', 'G.cdUM', 'G.Giacenza', 'G.dataInserimento')
            ->where(function ($q) use ($like) {
                $q->where('G.cdLotto', 'LIKE', $like)
                  ->orWhere('G.cdLottoFornitore', 'LIKE', $like);
            })->limit(50)->get();

        // 5. Anagrafica lotto su GP root (lotti fornitore / materiale in ingresso)
        $connRoot = DB::connection('sqlsrv_root_gp');
        $archivio = $connRoot->table('Lotto_Archivio as LA')
            ->leftJoin('Prodotti as P', 'P.IDProdotto', '=', 'LA.IdProdotto')
            ->select(
                'LA.Lotto', 'P.NomeProdotto', 'P.DescrizioneProdotto',
                'LA.idFornitore', 'LA.LottoProduttore', 'LA.dtScadenzaLotto',
                'LA.dtRegistrazione', 'LA.QtaIniziale', 'LA.PrezzoUnitario'
            )
            ->where('LA.Lotto', 'LIKE', $like)
            ->limit(25)->get();

        // 6. Rintracciabilità documentale: bolla di carico (fornitore) e bolla di uscita (cliente)
        $rintracciabilita = $connRoot->table('Rintracciabilita_VS')
            ->select(
                'TipoMovimento', 'DataMovimento', 'NomeProdotto', 'Lotto',
                'Qta', 'NRigaord', 'BollaCIA', 'FornitoreCIA', 'NmrBll',
                'BollaUscita', 'ClienteUscita', 'QTAUscita'
            )
            ->where('Lotto', 'LIKE', $like)
            ->limit(50)->get();

        // 7. Matricole / seriali associati
        $matricole = $connRoot->table('Matricole_Archivio')
            ->select('Matricola', 'idProdotto', 'dtInserimento')
            ->where('Matricola', 'LIKE', $like)
            ->limit(50)->get();

        // Risolve la macchina: IDProduzione -> Produzione.IDRis -> Risorse.Modello
        // (il campo Risorsa di AGG e' un codice interno GP non joinabile)
        $macchine = self::macchineDaProduzioni(
            $prodotto->pluck('IDProduzione')->merge($consumato->pluck('IDProduzione')),
            $connRoot
        );

        $conMacchina = function ($records) use ($macchine) {
            return $records->map(function ($r) use ($macchine) {
                $arr = (array) $r;
                $arr['Macchina'] = $macchine->get((int) ($arr['IDProduzione'] ?? 0));
                if (isset($arr['Risorsa'])) {
                    $arr['Risorsa'] = trim((string) $arr['Risorsa']);
                }
                return $arr;
            })->toArray();
        };

        // Dettagli degli ordini coinvolti (commessa, prodotto, cliente)
        $ordini = $prodotto->pluck('Ordine')
            ->merge($consumato->pluck('Ordine'))
            ->merge($fabb->pluck('Ordine'))
            ->filter()->unique()->values();

        $dettagliOrdini = [];
        if ($ordini->isNotEmpty()) {
            $dettagliOrdini = $conn->table('AGG_MASTER_TMP as M')
                ->leftJoin('AGG_PRODOTTI_TMP as P', 'P.cdProdotto', '=', 'M.cdProdotto')
                ->leftJoin('AGG_CLIENTI_TMP as C', 'C.cdCliente', '=', DB::raw("RIGHT('0000000000' + CAST(M.cdCliente AS varchar(10)), 10)"))
                ->select('M.cdOrdine', 'M.Commessa', 'M.cdProdotto', 'P.dsProdotto', 'C.dsCliente as cliente')
                ->whereIn('M.cdOrdine', $ordini->all())
                ->get()->toArray();
        }

        if ($prodotto->isEmpty() && $consumato->isEmpty() && $fabb->isEmpty() && $giacenze->isEmpty()
            && $archivio->isEmpty() && $rintracciabilita->isEmpty() && $matricole->isEmpty()) {
            return ['error' => "Nessuna traccia del lotto '{$lotto}' su GP (produzione, fabbisogni, giacenze, archivio, rintracciabilità)."];
        }

        return [
            'lotto' => $lotto,
            'prodotto_da_ordini' => $conMacchina($prodotto),
            'consumato_da_ordini' => $conMacchina($consumato),
            'fabbisogni_utilizzati' => $fabb->toArray(),
            'giacenza_attuale' => $giacenze->toArray(),
            'archivio_lotto' => $archivio->toArray(),
            'rintracciabilita_documenti' => $rintracciabilita->toArray(),
            'matricole' => $matricole->toArray(),
            'dettaglio_ordini' => $dettagliOrdini,
            'legenda' => [
                'prodotto_da_ordini' => 'Record di produzione che hanno GENERATO questo lotto (LottoOUT): Ordine, Fase, Macchina (nome linea), DataMov, quantita prodotta',
                'consumato_da_ordini' => 'Record di produzione che hanno USATO questo lotto come materiale in ingresso (LottoIN): l\'ordine che lo ha consumato e il lotto_prodotto_risultante',
                'fabbisogni_utilizzati' => 'Quantità del lotto impegnate/consumate su ordini (cdProdotto = materiale consumato, Consumo = qta consumata)',
                'giacenza_attuale' => 'Quantità del lotto ancora a stock/magazzino con prodotto e unità di misura',
                'archivio_lotto' => 'Anagrafica del lotto su GP: prodotto, fornitore, lotto del produttore, scadenza, quantità iniziale',
                'rintracciabilita_documenti' => 'Movimenti documentali del lotto: BollaCIA/FornitoreCIA = bolla di carico da fornitore, BollaUscita/ClienteUscita = bolla di vendita al cliente, NRigaord = riga ordine',
                'matricole' => 'Seriali/matricole associate al codice cercato',
            ],
        ];
    }

    /**
     * Mappa IDProduzione => nome macchina/linea.
     * Catena: Produzione.IDRis -> Risorse.Modello su sqlsrv_root_gp.
     * Il campo "Risorsa" delle tabelle AGG e' un codice interno GP non joinabile.
     */
    private static function macchineDaProduzioni(iterable $idProduzioni, ?\Illuminate\Database\Connection $connRoot = null): \Illuminate\Support\Collection
    {
        $ids = collect($idProduzioni)->map(fn($v) => (int) $v)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        $connRoot = $connRoot ?? DB::connection('sqlsrv_root_gp');
        $prodToRis = $connRoot->table('Produzione')
            ->select('IDProduzione', 'IDRis')
            ->whereIn('IDProduzione', $ids->all())
            ->get()->keyBy('IDProduzione');

        if ($prodToRis->isEmpty()) {
            return collect();
        }

        $risMap = $connRoot->table('Risorse')
            ->select('IDRisorsa', 'Modello')
            ->whereIn('IDRisorsa', $prodToRis->pluck('IDRis')->filter()->unique()->values()->all())
            ->get()->keyBy('IDRisorsa');

        return $prodToRis->map(fn($p) => $risMap->get($p->IDRis)->Modello ?? null);
    }

    /**
     * Esegue una query restituendo un errore descrittivo invece di propagare l'eccezione,
     * cosi' i tool multi-fonte restituiscono i dati disponibili anche se una fonte e' giu'.
     */
    private static function safeQuery(callable $fn)
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            return ['error' => 'Fonte dati non disponibile: ' . $e->getMessage()];
        }
    }

    private static function dipendentiEPresenze(array $args): array
    {
        $ambito = strtolower($args['ambito'] ?? 'dipendenti');
        $ricerca = trim($args['ricerca'] ?? '');
        $matricola = trim($args['matricola'] ?? '');
        $dataInizio = $args['data_inizio'] ?? date('Y-m-d', strtotime('-7 days'));
        $dataFine = $args['data_fine'] ?? date('Y-m-d');
        $tutto = in_array($ambito, ['entrambi', 'tutto'], true);
        $out = [];

        // L'anagrafica serve anche per risolvere la matricola per presenze/formazione
        if ($ricerca !== '' || $matricola !== '') {
            $term = $ricerca !== '' ? $ricerca : $matricola;
            $out['dipendenti'] = self::safeQuery(fn() => DB::connection('mysql_dipendenti')
                ->table('employees as E')
                ->leftJoin('departments as D', 'D.id', '=', 'E.department_id')
                ->leftJoin('designations as DS', 'DS.designation_id', '=', 'E.designation_id')
                ->select(
                    'E.name', 'E.cognome', 'E.employee_id', 'E.email', 'E.phone',
                    'E.hire_date', 'E.location', 'E.joining_mode', 'E.squadra_emergenze',
                    'D.department_name', 'DS.designation_name'
                )
                ->where(function ($q) use ($term) {
                    $like = "%{$term}%";
                    $q->where('E.name', 'LIKE', $like)
                      ->orWhere('E.cognome', 'LIKE', $like)
                      ->orWhere('E.email', 'LIKE', $like)
                      ->orWhere('E.employee_id', 'LIKE', $like)
                      ->orWhere('D.department_name', 'LIKE', $like);
                })
                ->orderBy('E.cognome')->limit(20)->get()->toArray());
        }

        // Se manca la matricola ma c'e' una ricerca, risolvila dal primo dipendente trovato
        if ($matricola === '' && $ricerca !== '' && !empty($out['dipendenti']) && is_array($out['dipendenti']) && !isset($out['dipendenti']['error'])) {
            $primo = $out['dipendenti'][0] ?? null;
            if ($primo && !empty($primo->employee_id)) {
                $matricola = (string) $primo->employee_id;
            }
        }

        // TeamSystem e hr_employees usano formati matricola diversi; prova tutte le varianti
        $matricole = $matricola !== ''
            ? array_values(array_unique([$matricola, str_pad($matricola, 10, '0', STR_PAD_LEFT), ltrim($matricola, '0') ?: $matricola]))
            : [];

        if (($tutto || $ambito === 'presenze') && $matricola !== '') {
            $ts = 'sqlsrv_teamsystem';
            $out['presenze'] = [
                'matricola' => $matricola,
                'periodo' => "{$dataInizio} -> {$dataFine}",
                'timbrature' => self::safeQuery(fn() => DB::connection($ts)->table('timbrature')
                    ->select('matricola', 'data', 'ora', 'verso', 'causale', 'terminale', 'tipo', 'data_competenza')
                    ->whereIn('matricola', $matricole)
                    ->whereBetween('data', [$dataInizio, $dataFine])
                    ->orderBy('data', 'desc')->orderBy('ora', 'desc')->limit(80)->get()->toArray()),
                'giustificazioni' => self::safeQuery(fn() => DB::connection($ts)->table('giustificazioni')
                    ->select('matricola', 'causale', 'inizio', 'fine', 'ore', 'tipo', 'stato',
                             'data_richiesta', 'data_autorizzata', 'responsabile', 'notes',
                             'destinazione', 'ragione_missione')
                    ->whereIn('matricola', $matricole)
                    ->where('inizio', '<=', $dataFine)
                    ->where('fine', '>=', $dataInizio)
                    ->orderBy('inizio', 'desc')->limit(50)->get()->toArray()),
                'risultati' => self::safeQuery(fn() => DB::connection($ts)->table('risultati')
                    ->select('matricola', 'data', 'causale', 'ore', 'hinizio', 'hfine', 'tipo_assenza')
                    ->whereIn('matricola', $matricole)
                    ->whereBetween('data', [$dataInizio, $dataFine])
                    ->orderBy('data', 'desc')->limit(80)->get()->toArray()),
            ];
        }

        if (($tutto || $ambito === 'formazione') && ($ricerca !== '' || $matricola !== '')) {
            $out['formazione'] = self::safeQuery(function () use ($ricerca, $matricole) {
                $q = DB::connection('mysql')->table('hr_employees')
                    ->select('id', 'nome', 'cognome', 'nome_completo', 'matricola', 'data_assunzione', 'dimesso');
                if ($matricole !== []) {
                    $q->whereIn('matricola', $matricole);
                } else {
                    $like = "%{$ricerca}%";
                    $q->where(fn($w) => $w->where('nome_completo', 'LIKE', $like)
                        ->orWhere('cognome', 'LIKE', $like)->orWhere('nome', 'LIKE', $like)
                        ->orWhere('matricola', 'LIKE', $like));
                }
                $emp = $q->orderBy('cognome')->first();
                // Fallback: se la matricola non matcha hr_employees, cerca per nome
                if (!$emp && $ricerca !== '' && $matricole !== []) {
                    $like = "%{$ricerca}%";
                    $emp = DB::connection('mysql')->table('hr_employees')
                        ->select('id', 'nome', 'cognome', 'nome_completo', 'matricola', 'data_assunzione', 'dimesso')
                        ->where(fn($w) => $w->where('nome_completo', 'LIKE', $like)
                            ->orWhere('cognome', 'LIKE', $like)->orWhere('nome', 'LIKE', $like))
                        ->orderBy('cognome')->first();
                }
                if (!$emp) {
                    return ['error' => 'Dipendente non trovato in hr_employees (db mysql).'];
                }

                $prof = DB::connection('mysql')->table('hr_employee_training_professionals as P')
                    ->leftJoin('hr_trainings as T', 'T.id', '=', 'P.formazione_id')
                    ->select('P.formazione', 'T.formazione as corso_catalogo', 'T.tipologia as tipologia_catalogo',
                             'P.tipologia', 'P.data_formazione', 'P.created_at')
                    ->where('P.employee_id', $emp->id)
                    ->orderBy('P.data_formazione', 'desc')->limit(50)->get()->toArray();

                $mand = DB::connection('mysql')->table('hr_employee_training_mandatories as M')
                    ->leftJoin('hr_trainings as T', 'T.id', '=', 'M.formazione_id')
                    ->select('T.formazione', 'M.data_formazione', 'M.data_scadenza', 'M.created_at')
                    ->where('M.employee_id', $emp->id)
                    ->orderBy('M.data_scadenza')->limit(50)->get()->toArray();

                return [
                    'dipendente' => $emp,
                    'corsi_professionali' => $prof,
                    'corsi_obbligatori' => $mand,
                ];
            });
        }

        if (empty($out)) {
            return ['error' => "Passa 'ricerca' (nome/cognome/reparto) o 'matricola', con ambito 'dipendenti', 'presenze', 'formazione' o 'tutto'."];
        }

        $out['legenda'] = [
            'dipendenti' => 'Anagrafica HR portale: name, cognome, employee_id (matricola), reparto, qualifica (designation_name), email, data assunzione',
            'timbrature' => 'Punch badge: data/ora, verso (E=entrata/U=uscita), causale, terminale',
            'giustificazioni' => 'Assenze/permessi/missioni: causale, inizio/fine, ore, stato autorizzazione',
            'risultati' => 'Esito giornaliero: ore lavorate/assenza per data',
            'formazione' => 'Corsi del dipendente su db mysql: corsi_professionali (data, tipologia) e corsi_obbligatori (data svolgimento, scadenza; NULL = da svolgere)',
        ];

        return $out;
    }

    private static function fornitoriEQualita(array $args): array
    {
        $ricerca = trim($args['ricerca'] ?? '');
        if ($ricerca === '') {
            return ['error' => 'Parametro "ricerca" obbligatorio (ragione sociale, codice SAP o email).'];
        }

        $conn = DB::connection('sqlsrv_fornitori');
        $like = "%{$ricerca}%";

        $fornitori = $conn->table('suppliers')
            ->select('id', 'ragioneSociale', 'nazione', 'citta', 'codiceSap', 'categoria',
                     'qualificato', 'critico', 'disattivo', 'rating', 'prezzo', 'servizio', 'email')
            ->where(function ($q) use ($like) {
                $q->where('ragioneSociale', 'LIKE', $like)
                  ->orWhere('codiceSap', 'LIKE', $like)
                  ->orWhere('email', 'LIKE', $like);
            })
            ->orderByDesc('qualificato')->orderBy('ragioneSociale')
            ->limit(10)->get();

        if ($fornitori->isEmpty()) {
            return ['count' => 0, 'fornitori' => [], 'nota' => 'Nessun fornitore trovato.'];
        }

        $ids = $fornitori->pluck('id')->take(5)->all();

        $cert = $conn->table('supplier_certifications as SC')
            ->leftJoin('certifications as C', 'C.id', '=', 'SC.certificato_id')
            ->select('SC.fornitore_id', 'C.titolo', 'C.sigla', 'C.valore_rating',
                     'SC.livello', 'SC.valutazione', 'SC.scadenza', 'SC.approvato', 'SC.data_acquisizione')
            ->whereIn('SC.fornitore_id', $ids)
            ->orderBy('SC.scadenza')->get()->groupBy('fornitore_id');

        $avvisi = $conn->table('notice_suppliers')
            ->select('supplier_id', 'titolo', 'testo', 'scadenza', 'visualizata', 'risposta', 'created_at')
            ->whereIn('supplier_id', $ids)
            ->orderBy('created_at', 'desc')->limit(30)->get()->groupBy('supplier_id');

        $result = $fornitori->map(function ($f) use ($cert, $avvisi) {
            $arr = (array) $f;
            $arr['certificazioni'] = ($cert->get($f->id) ?? collect())->values()->all();
            $arr['avvisi_nc'] = ($avvisi->get($f->id) ?? collect())->values()->all();
            return $arr;
        })->toArray();

        return [
            'count' => $fornitori->count(),
            'fornitori' => $result,
            'legenda' => [
                'rating/prezzo/servizio' => 'Punteggi di valutazione qualita, prezzo e servizio del fornitore',
                'certificazioni' => 'Certificazioni caricate dal fornitore (livello, valutazione, scadenza, approvato)',
                'avvisi_nc' => 'Avvisi/segnalazioni inviati al fornitore (NC, ritardi, richieste)',
            ],
        ];
    }

    private static function nonConformitaEEventi(array $args): array
    {
        $ricerca = trim($args['ricerca'] ?? '');
        $tipo = strtolower($args['tipo'] ?? 'entrambi');
        $dataInizio = $args['data_inizio'] ?? null;
        $dataFine = $args['data_fine'] ?? null;
        $out = [];

        if (in_array($tipo, ['non_conformita', 'entrambi'], true)) {
            $out['non_conformita'] = self::safeQuery(function () use ($ricerca, $dataInizio, $dataFine) {
                $q = DB::connection('mysql')->table('qt_conformitas as NC')
                    ->leftJoin('machineries as M', 'M.id', '=', 'NC.macchina')
                    ->select('NC.numero', 'NC.ol', 'NC.bobina', 'NC.stage', 'M.nome as macchina',
                             'NC.difetto', 'NC.fibre', 'NC.tipologia_difetto', 'NC.soluzione',
                             'NC.stato', 'NC.data_apertura', 'NC.data_chiusura', 'NC.anno',
                             'NC.note', 'NC.provenienza_fibra', 'NC.ftr_ottico', 'NC.ftr_rame');
                if ($ricerca !== '') {
                    $like = "%{$ricerca}%";
                    $q->where(function ($w) use ($like) {
                        $w->where('NC.ol', 'LIKE', $like)
                          ->orWhere('NC.bobina', 'LIKE', $like)
                          ->orWhere('NC.soluzione', 'LIKE', $like)
                          ->orWhere('NC.tipologia_difetto', 'LIKE', $like)
                          ->orWhere('NC.note', 'LIKE', $like)
                          ->orWhere('NC.numero', 'LIKE', $like);
                    });
                }
                if ($dataInizio) $q->where('NC.data_apertura', '>=', $dataInizio);
                if ($dataFine) $q->where('NC.data_apertura', '<=', $dataFine . ' 23:59:59');

                return $q->orderBy('NC.data_apertura', 'desc')->limit(30)->get()
                    ->map(function ($r) {
                        $arr = (array) $r;
                        $arr['stato'] = match ((int) ($arr['stato'] ?? 0)) {
                            1 => 'Aperto', 2 => 'In attesa di chiusura', 3 => 'Chiuso', default => $arr['stato'],
                        };
                        return $arr;
                    })->toArray();
            });
        }

        if (in_array($tipo, ['ehs', 'entrambi'], true)) {
            $out['eventi_ehs'] = self::safeQuery(function () use ($ricerca, $dataInizio, $dataFine) {
                $q = DB::connection('mysql')->table('ehs_events as E')
                    ->leftJoin('hr_departments as R', 'R.id', '=', 'E.reparto_id')
                    ->select('E.tipo_scheda', 'E.tipo_rilevazione', 'E.nome', 'E.cognome', 'E.matricola',
                             'E.data_evento', 'E.desc_dinamica', 'R.reparto',
                             'E.lesione_id', 'E.giorni_infortunio', 'E.tipo_evento_id',
                             'E.analisi_causa', 'E.data_chiusura');
                if ($ricerca !== '') {
                    $like = "%{$ricerca}%";
                    $q->where(function ($w) use ($like) {
                        $w->where('E.nome', 'LIKE', $like)->orWhere('E.cognome', 'LIKE', $like)
                          ->orWhere('E.matricola', 'LIKE', $like)->orWhere('E.desc_dinamica', 'LIKE', $like);
                    });
                }
                if ($dataInizio) $q->where('E.data_evento', '>=', $dataInizio);
                if ($dataFine) $q->where('E.data_evento', '<=', $dataFine . ' 23:59:59');

                return $q->orderBy('E.data_evento', 'desc')->limit(30)->get()->toArray();
            });
        }

        $out['legenda'] = [
            'non_conformita' => 'Report NC produzione: ol, bobina, stage fase, macchina, difetto, soluzione, stato (Aperto/In attesa/Chiuso)',
            'eventi_ehs' => 'Eventi sicurezza EHS: tipo evento/rilevazione, dipendente, data, dinamica, lesione, giorni infortunio',
        ];

        return $out;
    }

    private static function magazzinoGiacenzeMovimenti(array $args): array
    {
        $ricerca = trim($args['ricerca'] ?? '');
        if ($ricerca === '') {
            return ['error' => 'Parametro "ricerca" obbligatorio (prodotto, lotto, descrizione o documento).'];
        }
        $ambito = strtolower($args['ambito'] ?? 'entrambi');
        $like = "%{$ricerca}%";
        $out = [];

        if (in_array($ambito, ['giacenze', 'entrambi'], true)) {
            $out['giacenze'] = self::safeQuery(fn() => DB::connection('sqlsrv_gp')
                ->table('AGG_GIACENZE as G')
                ->leftJoin('AGG_PRODOTTI_TMP as P', 'P.cdProdotto', '=', 'G.cdProdotto')
                ->select('G.cdProdotto', 'P.dsProdotto', 'G.cdUM', 'G.Giacenza',
                         'G.cdLotto', 'G.cdLottoFornitore', 'G.dataInserimento')
                ->where(function ($w) use ($like) {
                    $w->where('G.cdProdotto', 'LIKE', $like)
                      ->orWhere('P.dsProdotto', 'LIKE', $like)
                      ->orWhere('G.cdLotto', 'LIKE', $like)
                      ->orWhere('G.cdLottoFornitore', 'LIKE', $like);
                })
                ->orderBy('G.cdProdotto')->limit(40)->get()->toArray());
        }

        if (in_array($ambito, ['movimenti', 'entrambi'], true)) {
            $out['movimenti_magazzino'] = self::safeQuery(fn() => DB::connection('mysql')
                ->table('pr_movements')
                ->select('materiale', 'descrizione', 'quantita', 'importo', 'um', 'lotto',
                         'plant', 'posizione_archiviazione', 'tipo_movimento',
                         'documento_materiale', 'data_pubblicazione', 'data_documento',
                         'testo_movimento', 'stato')
                ->where(function ($w) use ($like) {
                    $w->where('materiale', 'LIKE', $like)->orWhere('descrizione', 'LIKE', $like)
                      ->orWhere('lotto', 'LIKE', $like)->orWhere('documento_materiale', 'LIKE', $like);
                })
                ->orderBy('data_pubblicazione', 'desc')->limit(40)->get()->toArray());
        }

        $out['legenda'] = [
            'giacenze' => 'Quantita a stock su GP per prodotto/lotto (Giacenza + UM)',
            'movimenti_magazzino' => 'Movimenti registrati in MbTs: tipo_movimento (classe movimento SAP), documento, qta, importo',
        ];

        return $out;
    }

    private static function assetEImpianti(array $args): array
    {
        $ricerca = trim($args['ricerca'] ?? '');
        if ($ricerca === '') {
            return ['error' => 'Parametro "ricerca" obbligatorio (tag, seriale, modello, dipendente, hostname o IP).'];
        }
        $ambito = strtolower($args['ambito'] ?? 'entrambi');
        $like = "%{$ricerca}%";
        $out = [];

        if (in_array($ambito, ['it', 'entrambi'], true)) {
            $out['asset_it'] = self::safeQuery(fn() => DB::connection('mysql')
                ->table('it_assets as A')
                ->leftJoin('it_categories as C', 'C.id', '=', 'A.category_id')
                ->leftJoin('it_locations as L', 'L.id', '=', 'A.location_id')
                ->select('A.asset_tag', 'A.serial_number', 'A.brand', 'A.model', 'A.status',
                         'A.purchase_date', 'A.warranty_expiry', 'A.quantity',
                         'C.name as categoria', 'L.name as sede')
                ->where(function ($w) use ($like) {
                    $w->where('A.asset_tag', 'LIKE', $like)->orWhere('A.serial_number', 'LIKE', $like)
                      ->orWhere('A.brand', 'LIKE', $like)->orWhere('A.model', 'LIKE', $like)
                      ->orWhere('A.notes', 'LIKE', $like);
                })
                ->limit(25)->get()->toArray());

            $out['assegnazioni_it'] = self::safeQuery(fn() => DB::connection('mysql')
                ->table('it_asset_assignments as AA')
                ->join('it_assets as A', 'A.id', '=', 'AA.asset_id')
                ->leftJoin('hr_employees as E', 'E.id', '=', 'AA.employee_id')
                ->select('A.asset_tag', 'A.brand', 'A.model',
                         'E.nome_completo as assegnato_a', 'E.matricola',
                         'AA.assigned_at', 'AA.returned_at', 'AA.status', 'AA.assigned_quantity')
                ->where(function ($w) use ($like) {
                    $w->where('A.asset_tag', 'LIKE', $like)->orWhere('A.model', 'LIKE', $like)
                      ->orWhere('E.nome_completo', 'LIKE', $like)->orWhere('E.matricola', 'LIKE', $like);
                })
                ->orderBy('AA.assigned_at', 'desc')->limit(30)->get()->toArray());
        }

        if (in_array($ambito, ['impianti', 'entrambi'], true)) {
            $out['asset_impianti'] = self::safeQuery(fn() => DB::connection('mysql')
                ->table('pl_assets')
                ->select('codice_asset', 'tipo_asset', 'marca', 'modello', 'numero_seriale',
                         'stato', 'condizione_asset', 'emp_id', 'utente', 'nome_utente_effetivo',
                         'hostName', 'ip_address', 'anydesk_alias', 'data_allocazione',
                         'fine_garanzia', 'stato_monitoraggio', 'sistema_operativo')
                ->where(function ($w) use ($like) {
                    $w->where('codice_asset', 'LIKE', $like)->orWhere('hostName', 'LIKE', $like)
                      ->orWhere('nome_utente_effetivo', 'LIKE', $like)->orWhere('utente', 'LIKE', $like)
                      ->orWhere('modello', 'LIKE', $like)->orWhere('numero_seriale', 'LIKE', $like)
                      ->orWhere('anydesk_alias', 'LIKE', $like)->orWhere('ip_address', 'LIKE', $like);
                })
                ->limit(25)->get()->toArray());
        }

        $out['legenda'] = [
            'asset_it' => 'Inventario IT: tag, seriale, marca/modello, categoria, sede, garanzia',
            'assegnazioni_it' => 'A chi e\' assegnato ogni asset (returned_at NULL = ancora in dotazione)',
            'asset_impianti' => 'Asset registrati su modulo PL: workstation/PC con hostName, IP, AnyDesk, stato monitoraggio',
        ];

        return $out;
    }

    private static function taskEWorkflow(array $args): array
    {
        $ricerca = trim($args['ricerca'] ?? '');
        $soloAperti = (bool) ($args['solo_aperti'] ?? false);
        $like = "%{$ricerca}%";

        return [
            'task' => self::safeQuery(fn() => DB::connection('mysql')->table('tasks as T')
                ->leftJoin('task_areas as A', 'A.id', '=', 'T.area_id')
                ->select('T.codice', 'T.titolo', 'T.descrizione', 'T.stato', 'T.completamento',
                         'T.priorieta', 'T.data_scadenza', 'T.data_chiusura', 'T.created_at',
                         'T.richiedente', 'A.area', 'A.sigla')
                ->when($ricerca !== '', fn($q) => $q->where(fn($w) =>
                    $w->where('T.codice', 'LIKE', $like)->orWhere('T.titolo', 'LIKE', $like)
                      ->orWhere('T.descrizione', 'LIKE', $like)))
                ->when($soloAperti, fn($q) => $q->whereNull('T.data_chiusura')->where('T.completamento', '<', 100))
                ->orderBy('T.data_scadenza')->limit(25)->get()->toArray()),
            'workflow_commesse' => self::safeQuery(fn() => DB::connection('mysql')->table('wf_orders')
                ->select('commessa', 'commessa_sistema', 'revisione', 'tipologia', 'stato',
                         'data_approvazione', 'created_at')
                ->when($ricerca !== '', fn($q) => $q->where(fn($w) =>
                    $w->where('commessa', 'LIKE', $like)->orWhere('commessa_sistema', 'LIKE', $like)))
                ->orderBy('created_at', 'desc')->limit(20)->get()->toArray()),
            'legenda' => [
                'task' => 'Attivita assegnate: codice, titolo, area, stato (3=da approvare), completamento %, scadenza',
                'workflow_commesse' => 'Flussi di approvazione: commessa, tipologia (1=Commessa,3=Revisione), stato In-Approval/Approvato',
            ],
        ];
    }

    private static function consuntiviEPreventivi(array $args): array
    {
        $ordine = trim($args['ordine'] ?? '');
        $ricerca = trim($args['ricerca'] ?? '');
        $out = [];

        if ($ordine !== '') {
            $out['consuntivo_ordine'] = self::safeQuery(function () use ($ordine) {
                $rows = DB::connection('mysql')->table('work_statuses as W')
                    ->leftJoin('work_status_heads as H', 'H.id', '=', 'W.head')
                    ->select(
                        'W.order', 'W.father', 'W.order_row',
                        'W.material_1', 'W.material_description_1',
                        'W.work_center', 'W.total_order_quantity', 'W.um', 'W.confirmed_quantity',
                        'W.activity_machine_hours', 'W.machine_cost', 'W.activity_manpower_hours',
                        'W.manpower_cost', 'W.machine_cost_manpower',
                        'W.material_2', 'W.material_description_2', 'W.requirement_quantity',
                        'W.quantity_2', 'W.material_cost', 'W.cost_material',
                        'W.result_1', 'W.result_2', 'W.check_row',
                        'H.status as stato_import', 'H.total_final'
                    )
                    ->where(function ($w) use ($ordine) {
                        $w->where('W.order', $ordine)->orWhere('W.order', 'LIKE', "%{$ordine}%");
                    })
                    ->orderBy('W.date_created', 'desc')->limit(200)->get();

                return [
                    'num_righe' => $rows->count(),
                    'totale_macchina_manodopera' => round($rows->sum(fn($r) => (float) $r->result_1), 2),
                    'totale_materiali' => round($rows->sum(fn($r) => (float) $r->result_2), 2),
                    'totale_consuntivo' => round($rows->sum(fn($r) => (float) $r->result_1 + (float) $r->result_2), 2),
                    'righe' => $rows->take(60)->toArray(),
                ];
            });
        }

        if ($ordine === '' || $ricerca !== '') {
            $out['preventivi'] = self::safeQuery(fn() => DB::connection('mysql')->table('to_quotes as Q')
                ->leftJoin('to_clients as C', 'C.id', '=', 'Q.cliente_id')
                ->select('Q.numero', 'Q.rdo', 'Q.parametro', 'Q.data_rdo', 'Q.data_preventivo',
                         'Q.nota', 'Q.cu', 'C.ragione_sociale as cliente')
                ->when($ricerca !== '', fn($q) => $q->where(fn($w) =>
                    $w->where('Q.numero', 'LIKE', "%{$ricerca}%")
                      ->orWhere('Q.rdo', 'LIKE', "%{$ricerca}%")
                      ->orWhere('C.ragione_sociale', 'LIKE', "%{$ricerca}%")))
                ->orderBy('Q.data_preventivo', 'desc')->limit(20)->get()->toArray());
        }

        if (empty($out)) {
            return ['error' => "Passa 'ordine' (OL) per il consuntivo o 'ricerca' per i preventivi."];
        }

        $out['legenda'] = [
            'consuntivo_ordine' => 'Righe stato lavori: result_1 = costo macchina+manodopera della riga, result_2 = costo materiale; totali calcolati',
            'preventivi' => 'Preventivi cavi: numero, RDO, cliente, date',
        ];

        return $out;
    }

    private static function merceInTransito(array $args): array
    {
        $ricerca = trim($args['ricerca'] ?? '');
        $anno = (int) ($args['anno'] ?? 0);
        $mese = (int) ($args['mese'] ?? 0);
        $like = "%{$ricerca}%";

        return [
            'transiti' => self::safeQuery(fn() => DB::connection('mysql')
                ->table('fi_goods_transit_rows as R')
                ->join('fi_goods_transit_heads as H', 'H.id', '=', 'R.head')
                ->select('H.anno', 'H.mese', 'R.date_row', 'R.client', 'R.code_client',
                         'R.item', 'R.material', 'R.description', 'R.type', 'R.commessa',
                         'R.recipient', 'R.city', 'R.postal_code', 'R.unit',
                         'R.qty_value', 'R.delivered_qty', 'R.cost_value',
                         'R.document', 'R.km_distance')
                ->when($ricerca !== '', fn($q) => $q->where(fn($w) =>
                    $w->where('R.client', 'LIKE', $like)->orWhere('R.item', 'LIKE', $like)
                      ->orWhere('R.material', 'LIKE', $like)->orWhere('R.description', 'LIKE', $like)
                      ->orWhere('R.commessa', 'LIKE', $like)->orWhere('R.recipient', 'LIKE', $like)
                      ->orWhere('R.document', 'LIKE', $like)->orWhere('R.city', 'LIKE', $like)))
                ->when($anno, fn($q) => $q->where('H.anno', $anno))
                ->when($mese, fn($q) => $q->where('H.mese', $mese))
                ->orderBy('H.anno', 'desc')->orderBy('H.mese', 'desc')->orderBy('R.date_row', 'desc')
                ->limit(40)->get()->toArray()),
            'legenda' => [
                'transiti' => 'Righe merce in viaggio: cliente, articolo, commessa, destinatario, qta, valore, km distanza; anno/mese = periodo snapshot',
            ],
        ];
    }

    private static function schemaGp(array $args): array
    {
        $connection = $args['connection'] ?? 'sqlsrv_root_gp';
        $allowedConnections = self::CONNESSIONI_CONSENTITE;
        if (!in_array($connection, $allowedConnections, true)) {
            return ['error' => "Connessione non consentita. Usa una tra: " . implode(', ', $allowedConnections)];
        }

        $conn = DB::connection($connection);
        $isMysql = $conn->getDriverName() === 'mysql';
        $tabella = trim($args['tabella'] ?? '');
        $ricerca = trim($args['ricerca'] ?? '');

        // Colonne di una tabella specifica
        if ($tabella !== '') {
            $cols = $conn->select(
                $isMysql
                    ? 'SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH
                       FROM INFORMATION_SCHEMA.COLUMNS
                       WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION'
                    : 'SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH
                       FROM INFORMATION_SCHEMA.COLUMNS
                       WHERE TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
                [$tabella]
            );

            if (empty($cols)) {
                return ['error' => "Tabella o vista '{$tabella}' non trovata su {$connection}."];
            }

            return [
                'tabella' => $tabella,
                'num_colonne' => count($cols),
                'colonne' => $cols,
            ];
        }

        // Elenco tabelle/viste
        $sql = 'SELECT TABLE_NAME, TABLE_TYPE FROM INFORMATION_SCHEMA.TABLES';
        if ($isMysql) {
            $sql .= ' WHERE TABLE_SCHEMA = DATABASE()';
        }
        $params = [];
        if ($ricerca !== '') {
            $sql .= ($isMysql ? ' AND' : ' WHERE') . ' TABLE_NAME LIKE ?';
            $params[] = "%{$ricerca}%";
        }
        $sql .= ' ORDER BY TABLE_TYPE, TABLE_NAME';

        $rows = $conn->select($sql, $params);

        return [
            'count' => count($rows),
            'tabelle_e_viste' => array_slice($rows, 0, 100),
            'nota' => 'Per vedere le colonne di una tabella usa il parametro "tabella".',
        ];
    }

    private static function querySqlReadonly(array $args): array
    {
        $sql = trim($args['sql'] ?? '');
        $connection = $args['connection'] ?? 'sqlsrv_gp';

        // Validazione stringente: solo connessioni ammesse
        $allowedConnections = self::CONNESSIONI_CONSENTITE;
        if (!in_array($connection, $allowedConnections, true)) {
            return ['error' => "Connessione non consentita. Usa una tra: " . implode(', ', $allowedConnections)];
        }

        // Rigoroso controllo sola lettura: impedisce INSERT, UPDATE, DELETE, DROP, ALTER, EXEC, TRUNCATE
        if (!preg_match('/^\s*SELECT\b/i', $sql)) {
            return ['error' => 'Sono consentite solo query SELECT di lettura.'];
        }

        $blockedKeywords = ['INSERT', 'UPDATE', 'DELETE', 'DROP', 'ALTER', 'TRUNCATE', 'EXEC', 'EXECUTE', 'MERGE', 'GRANT', 'REVOKE', 'CREATE'];
        foreach ($blockedKeywords as $kw) {
            if (preg_match('/\b' . $kw . '\b/i', $sql)) {
                return ['error' => "Parola chiave vietata rilevata: {$kw}. Solo query SELECT di lettura consentite."];
            }
        }

        try {
            $results = DB::connection($connection)->select($sql);
        } catch (Throwable $e) {
            return [
                'error' => "Query fallita su {$connection}: " . $e->getMessage(),
                'suggerimento' => "Nomi di tabelle/colonne errati o connessione sbagliata. "
                    . "Su sqlsrv_gp esistono SOLO le tabelle AGG_*; Ordini, Clienti, Prodotti, Produzione ecc. su sqlsrv_root_gp; "
                    . "HR su mysql_dipendenti; fornitori su sqlsrv_fornitori; timbrature su sqlsrv_teamsystem; il resto (task, NC, asset, magazzino, consuntivi) su mysql. "
                    . "Usa schema_gp (parametro 'connection' + 'tabella') per verificare i nomi reali prima di riprovare.",
            ];
        }

        // Tronca se troppi record per non saturare la memoria del prompt
        $capped = array_slice($results, 0, 50);

        return [
            'total_rows_returned' => count($results),
            'rows_shown' => count($capped),
            'rows' => $capped,
        ];
    }
}
