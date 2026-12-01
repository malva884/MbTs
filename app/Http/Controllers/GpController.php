<?php

namespace App\Http\Controllers;

use App\Exports\FabbisogniOrdiniExport;
use App\Exports\Produzione;
use App\Exports\ProduzioneBi;
use App\Exports\TracciabilitaExport;
use App\Exports\VelocitaOrdiniExport;
use App\Mail\ProduzioneUpdate;
use App\Services\GpDatiMacchinaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Maatwebsite\Excel\Facades\Excel;
use Revolution\Google\Sheets\Facades\Sheets;

class GpController extends Controller
{
    public function getMateriale($ol){
        // recupero il dettaglio del matariale da GP
    /*    $result = DB::connection('sqlsrv_gp')->table('STL_OrdiniMaster_V')->select('STL_OrdiniMaster_V.*','STL_Materiali_V.Descrizione')
            ->join('STL_Materiali_V','STL_Materiali_V.IDProdotto','STL_OrdiniMaster_V.IDProdotto')
            ->where('STL_OrdiniMaster_V.OrdineCliente','=','0000'.$ol)
            ->first();
	*/		
		$result = DB::connection('sqlsrv_gp')->table('AGG_MASTER_TMP')->select('AGG_MASTER_TMP.cdProdotto AS Prodotto','AGG_PRODOTTI_TMP.dsProdotto AS Descrizione','AGG_PRODOTTI_TMP.Conversione')
            ->join('AGG_PRODOTTI_TMP','AGG_PRODOTTI_TMP.cdProdotto','AGG_MASTER_TMP.cdProdotto')
            ->where('AGG_MASTER_TMP.cdOrdine','=',$ol)
            ->first();

		if(empty($result->Prodotto)){
            $result = DB::connection('sqlsrv_root_gp')
                ->table('Produzione as PRD')
                ->select('P.NomeProdotto AS Prodotto','P.DescrizioneProdotto AS Descrizione','P.Conversione12 AS Conversione')
                ->join('Dettagli_sugli_ordini as DSO', 'DSO.IDDettagliOrdini', '=', 'PRD.IDDettOrd')
                ->join('Dettagli_Master as DM','DM.idMaster','=','DSO.IDMaster')
                ->join('Prodotti as P','P.IDProdotto','=','PRD.IDArticolo')
                ->where('PRD.Confermato',1)
                ->where('PRD.Significativo',1)
                ->where('PRD.IdSchedaPrdOrdineAcc',0)
                ->where('DM.NRigaOrd',$ol)->orWhere('DM.NRigaOrd','0000'.$ol)
                ->first();
        }			

        return response()->json($result);
    }

    /**
     * Lookup rapido per scansione barcode: dato il batch / numero bobbina
     * (cdLotto in GP) restituisce ol, prodotto, numero fibre e chilometri.
     * Usato dall'inserimento veloce nei rapportini checker.
     */
    public function bobina($batch)
    {
        // normalizza il codice sparato (es. "BATCH/12345" -> "12345")
        $batch = trim((string) $batch);
        if (str_contains($batch, '/')) {
            $parts = array_values(array_filter(array_map('trim', explode('/', $batch))));
            $batch = (string) end($parts);
        }

        $result = [
            'found'       => false,
            'duplicate'   => false,
            'invalid'     => false,
            'esaurita'    => false,
            'fo_provate'  => null,
            'num_reports' => 0,
            'lotto'       => $batch,
            'ol'          => null,
            'prodotto'    => null,
            'descrizione' => null,
            'num_fo'      => null,
            'km'          => null,
            'um'          => null,
        ];

        // batch di test / fittizi: non accettati via scansione -> inserimento manuale
        if (preg_match('/^PROVA/i', $batch) || preg_match('/^9+$/', $batch)) {
            $result['invalid'] = true;

            return response()->json($result);
        }

        // la bobbina puo' essere provata in piu' riprese (turni diversi):
        // si arricchisce la risposta con le fibre gia' provate,
        // il blocco scatta solo se la bobina risulta gia' esaurita
        $stat = DB::table('qt_checker_reports')
            ->where('coil', $batch)
            ->selectRaw('COUNT(*) as num_reports, COALESCE(SUM(fo_try), 0) as fo_provate')
            ->first();

        if ($stat && $stat->num_reports > 0) {
            $result['duplicate']   = true;
            $result['fo_provate']  = (float) $stat->fo_provate;
            $result['num_reports'] = (int) $stat->num_reports;
        }

        // Ricerca per lotto/bobbina nella produzione esportata:
        // LottoOUT -> Ordine (OL) -> cdProdotto (MASTER) -> fibre (PRODOTTI)
        $row = DB::connection('sqlsrv_gp')
            ->table('AGG_EXP_PRODUZIONE_TMP as PRD')
            ->join('AGG_MASTER_TMP as M', 'M.cdOrdine', '=', 'PRD.Ordine')
            ->leftJoin('AGG_PRODOTTI_TMP as P', 'P.cdProdotto', '=', 'M.cdProdotto')
            ->select(
                'PRD.IDProduzione',
                'PRD.Ordine',
                'PRD.Risorsa',
                'PRD.quantita',
                'PRD.LottoOUT',
                'M.cdProdotto',
                'P.dsProdotto',
                'P.Conversione'
            )
            ->where('PRD.LottoOUT', $batch)
            ->orderBy('PRD.IDProduzione', 'desc')
            ->first();

        if (!empty($row)) {
            $result['found']       = true;
            $result['ol']          = str_pad(ltrim(trim((string) $row->Ordine), '0'), 8, '0', STR_PAD_LEFT);
            $result['prodotto']    = $this->gpUtf8(trim((string) ($row->cdProdotto ?? '')));
            $result['descrizione'] = $this->gpUtf8(trim((string) ($row->dsProdotto ?? '')));
            $result['num_fo']      = is_numeric($row->Conversione) ? (int) floor((float) $row->Conversione) : null;
            $result['km']          = is_numeric($row->quantita) ? round((float) $row->quantita, 3) : null;

            // bobina gia' provata per intero in rapportini precedenti
            if ($result['duplicate'] && $result['num_fo'] !== null && $result['fo_provate'] >= $result['num_fo'])
                $result['esaurita'] = true;
        }

        return response()->json($result);
    }

    private function gpUtf8($value)
    {
        return is_string($value) ? mb_convert_encoding($value, 'UTF-8', 'Windows-1252') : $value;
    }

	  public function produzioneBobine(Request $request)
    {
        $ordine = $request->ordineBy;

        $listBob = [];

        $results = DB::connection('sqlsrv_root_gp')->table('MQ_Produzione_24')
            //->select(DB::raw('COUNT(*) as numero_bobine'), DB::raw('SUM(cicli) as km'),'Ordine','Prodotto')
            ->select( 'cicli','Ordine','Prodotto','Dettaglio')
            ->where('cicli','>',0)
            ->where('cdMateriale',20)
            ->where('Prodotto','NOT LIKE','COL%')
            ->where('Anno',$request->anno)
            ->where('Mese',5)
            ->Where(function ($query) use ($ordine) {
                if ($ordine)
                    $query->Where('Ordine',$ordine);
            })
           // ->groupBy('Ordine','Prodotto')
            ->get();

        foreach ($results as $result){
            $ordine = str_replace(" ","",$result->Ordine);
            $stage = $this->getStage($result->Prodotto);


           // foreach ($objs as $obj){
                $dettaglio = explode("/", $result->Dettaglio);
                if(empty($listBob[$ordine])){
                    $listBob[$ordine]['fase'] = $dettaglio[count($dettaglio)-1];
                    $listBob[$ordine]['stage'] = $stage;
                    $listBob[$ordine]['gp'] = 1;
                    $listBob[$ordine]['km'] = round($result->cicli,2);
                    $listBob[$ordine]['materiale'] = $result->Prodotto;
                }elseif(!empty($listBob[$ordine]) && $listBob[$ordine]['fase'] == $dettaglio[count($dettaglio)-1]){
                    $listBob[$ordine]['gp'] = $listBob[$ordine]['gp'] + 1;
                    $listBob[$ordine]['km'] = round($listBob[$ordine]['km'] + $result->cicli,2);
                }elseif(!empty($listBob[$ordine]) && $dettaglio[count($dettaglio)-1] > $listBob[$ordine]['fase'] ){
                    $listBob[$ordine]['fase'] = $dettaglio[count($dettaglio)-1];
                    $listBob[$ordine]['gp'] =  1;
                    $listBob[$ordine]['km'] = round($result->cicli,2);
                }
           // }
        }

        $sheet_num_bobs = Sheets::spreadsheet('1EMdKONvY8Z1ghQnnhcM3hTE4jpGOQX81rooTQzRPSFM')->sheet('TOT BOB X OL')->all();
        foreach ($sheet_num_bobs as $row) {

            if (!empty($row[6]) && is_numeric($row[6])){
                $ordine = str_replace(" ","",$row[4]);
                if(empty( $listBob[$ordine]['stage']))
                    $listBob[$ordine]['stage'] = '-';
                $listBob[$ordine]['sheet'] = (!empty($listBob[$ordine]['sheet']) ? $listBob[$ordine]['sheet']:0) + $row[6];
            }

            if (!empty($row[10]) && is_numeric($row[10])){
                $ordine = str_replace(" ","",$row[8]);
                if(empty( $listBob[$ordine]['stage']))
                    $listBob[$ordine]['stage'] = '-';
                $listBob[$ordine]['sheet'] = (!empty( $listBob[$ordine]['sheet']) ?  $listBob[$ordine]['sheet']:0) + $row[10];
            }

            if (!empty($row[14]) && is_numeric($row[14])){
                $ordine = str_replace(" ","",$row[12]);
                if(empty( $listBob[$ordine]['stage']))
                    $listBob[$ordine]['stage'] = '-';
                $listBob[$ordine]['sheet'] = (!empty( $listBob[$ordine]['sheet'] ) ?  $listBob[$ordine]['sheet'] :0) + $row[14];

            }

        }

		ksort($listBob);
        return response()->json($listBob);
    }

    private function getStage($prodotto)
    {
        $tmp[1] = substr($prodotto, 0, 1);
        $tmp[2] = substr($prodotto, 1, 1);
        $tmp[3] = substr($prodotto, 2, 1);
        switch ($tmp[1]) {
            case 'P':
               if ($tmp[2] == 'E' && $tmp[3] == 'B') {
                    return 'JAC';
                }
                elseif ($tmp[2] == 'E' && $tmp[3] == 'S') {
                    return 'JAC';
                }else {
                   return '-';
                }
                break;
            case 'B':
                if ($tmp[2] == 'U') {
                    return 'BUF';
                }  else {
                    return '-';
                }
                break;
            case 'S':
                if ($tmp[2] == 'Z') {
                    return 'STR';
                } elseif ($tmp[2] == 'F') {
                    return 'JAC';
                } else {
                    return '-';
                }
                break;
            case 'F':
               if ($tmp[2] == 'C' || (is_numeric($tmp[2]) && $tmp[2] == 8)) {
                   return 'JAC';
                }
                elseif ($tmp[2] == 'I' && $tmp[3] == 'L') {
                    return 'STR';
                }else {
                   return '-';
                }
                break;
            default:
                return '-';
        }
    }
	
	public function bi_produzione(Request $request)
    {
		$dataBy = $request->get('data');
        if(empty($dataBy))
            $dataBy = date('Y-m-d');
        $groups = $request->get('groups');
        $lavorazioneBy = $request->get('lavorazione');
        $materialeBy = $request->get('materiale');
        $tipologiaBy = $request->get('tipologia');
		$ordineBy = $request->get('ordine');
        $macchineBy = $request->get('macchine');

        $result = DB::connection('sqlsrv_root_gp')
            ->table('Produzione as PRD')
            //->select(DB::raw('SUM(CASE WHEN UM.UM = "km" THEN PRD.#Cicli ELSE PRD.#Cicli/1000 END) as quantita'))
            ->select(DB::raw("CONCAT( Year(PRD.DataOraInizio),'-',MONTH(PRD.DataOraInizio)) AS Periodo"),'ProdNuovi.cdMateriale','R.Modello AS Macchina','P.NomeProdotto AS Prodotto','P.DescrizioneProdotto','P.Conversione12 As NumeroFibre', 'UM.UM AS UM', DB::raw("SUM(CASE WHEN UM.UM = 'km' THEN PRD.#Cicli ELSE PRD.#Cicli/1000 END) as quantita"))
            //->select('P.NomeProdotto AS Prodotto', 'DM.NRigaOrd AS Ordine', 'P.Conversione12 As NumeroFibre','UMP.UM AS UM','PRD.#Cicli as Quantita')
            ->join('Dettagli_sugli_ordini as DSO', 'DSO.IDDettagliOrdini', '=', 'PRD.IDDettOrd')
            ->join('Dettagli_Master as DM','DM.idMaster','=','DSO.IDMaster')
            ->join('Prodotti as P','P.IDProdotto','=','PRD.IDArticolo')
            ->join('UM','UM.IDUM','=','DSO.IDUM')
            ->join('Risorse as R','R.IDRisorsa','=','PRD.IDRis')
            ->join('GP_NX_AGG.dbo.AGG_PRODOTTI_TMP AS ProdNuovi','ProdNuovi.cdProdotto','P.NomeProdotto')
            ->join("GP_NX_AGG.dbo.AGG_DETTAGLI_TMP as DT1",function($join){
                $join->on("DT1.cdOrdine","=",DB::raw("replace(DM.NRigaOrd, '00009', '9')"))
                    ->on("DSO.CodPrel","=","DT1.numFase");
            })
            ->Where(function ($query) use ($dataBy) {
                if ($dataBy){
                    $dataBy = explode(' to ',$dataBy);
                    if(count($dataBy) == 2)
                        $query->whereBetween('PRD.DataOraFine', [$dataBy[0].' 00:00:00:000',$dataBy[1].' 23:59:59:990']);
                    else
                        $query->whereDate('PRD.DataOraFine', $dataBy);
                }
            })
            ->whereIn('DT1.ControlKey',['PP03','ZP03'])
            ->where('PRD.Confermato',1)
            ->where('PRD.Significativo',1)
            ->where('PRD.IdSchedaPrdOrdineAcc',0)
            ->where('PRD.#Cicli','>',0)
            ->Where(function ($query) use ($tipologiaBy) {
                if ($tipologiaBy)
                    $query->where('ProdNuovi.cdMateriale', $tipologiaBy);
            })
            ->Where(function ($query) use ($materialeBy) {
                if ($materialeBy)
                    $query->where('P.NomeProdotto', 'LIKE','%'.$materialeBy.'%');
            })
            ->Where(function ($query) use ($macchineBy) {
                if ($macchineBy) {
                    $lista = is_array($macchineBy) ? $macchineBy : explode(',', $macchineBy);
                    $query->whereIn('R.Modello', $lista);
                }
            })
			->Where(function ($query) use ($ordineBy) {
                if ($ordineBy)
                    $query->where('PRD.NRigaOrd','LIKE','%'.$ordineBy.'%');
            })
            ->Where(function ($query) use ($lavorazioneBy) {
                if ($lavorazioneBy){
                    switch ($lavorazioneBy) {
                        case 'bu':
                            $query->where('P.NomeProdotto','LIKE','BUF%');
                            break;
                        case 'sz':
                            $query->where('P.NomeProdotto','LIKE','SZ%');
                            break;
                        case 'sf':
                            //$query->where('P.NomeProdotto', 'NOT LIKE', 'SFSPB1C0001%');
                            $query->where(function ($q) {
                                $q->where('PRD.DataOraInizio', '>', '2026-10-31')
                                    ->orWhere(function ($sub) {
                                        $sub->where('PRD.DataOraInizio', '<=', '2026-10-31')
                                            ->where('P.NomeProdotto', 'NOT LIKE', 'SFSPB1C0001%');
                                    });
                            });
                            $query->Where('P.NomeProdotto', 'LIKE', 'SF%')->orWhere('P.NomeProdotto', 'LIKE', 'FC%');
                            $query->where('DM.NRigaOrd', 'NOT LIKE', '94%')->Where('DM.NRigaOrd', 'NOT LIKE', '93%');
                            $query->where('R.Modello','NOT LIKE', 'BV%');
                            break;
                        case 'mk':
                            $query->Where('P.NomeProdotto','LIKE','FC%');
                            $query->where('DM.NRigaOrd','LIKE','94%');
                            break;
                        case 'f':
                            $query->Where('P.NomeProdotto','LIKE','F1%')
                                ->orWhere('P.NomeProdotto','LIKE','F2%')
                                ->orWhere('P.NomeProdotto','LIKE','F3%')
                                ->orWhere('P.NomeProdotto','LIKE','F4%')
                                ->orWhere('P.NomeProdotto','LIKE','F5%')
                                ->orWhere('P.NomeProdotto','LIKE','F6%')
                                ->orWhere('P.NomeProdotto','LIKE','F7%')
                                ->orWhere('P.NomeProdotto','LIKE','F9%');
                            break;
                        case 's':
                            $query->Where('P.NomeProdotto','LIKE','S1%')
                                ->orWhere('P.NomeProdotto','LIKE','S2%')
                                ->orWhere('P.NomeProdotto','LIKE','S3%')
                                ->orWhere('P.NomeProdotto','LIKE','S4%')
                                ->orWhere('P.NomeProdotto','LIKE','S5%')
                                ->orWhere('P.NomeProdotto','LIKE','S6%')
                                ->orWhere('P.NomeProdotto','LIKE','S7%')
                                ->orWhere('P.NomeProdotto','LIKE','S8%')
                                ->orWhere('P.NomeProdotto','LIKE','S9%');
                            break;
                    }
                }
            })
            //->where('Conversione12',24) //umero Fibre
            ->groupBy( 'P.NomeProdotto','P.Conversione12','UM.UM','R.Modello','ProdNuovi.cdMateriale','P.DescrizioneProdotto',DB::raw('Year(DataOraInizio)'),DB::raw('Month(DataOraInizio)'))
            ->get();
			
	

       
        return response()->json($result);
    }
	
	public function strisciate(Request $request)
    {
        $olBy = $request->get('ordine');
        $materialeBy = $request->get('materiale');
        $umBy = $request->get('um');
        $dataBy = $request->get('data');
        $fibreBy = $request->get('num_fibre');
        $noQuantitaBy = $request->get('no_quantita');
        if(empty($dataBy))
            $dataBy = date('Y-m-d');

        $orderBy = $request->get('orderBy');
        $sortByName = $request->get('sortBy');
        if(empty($sortByName)){
            $sortByName = 'NumeroOrdineAcquisto';
            $orderBy = 'desc';
        }



        $result = DB::connection('sqlsrv_root_gp')
            ->table('200134_MB.dbo.Produzione as PRD')
            ->select('PRD.DataOraInizio','PRD.DataOraFine', 'O.NumeroOrdineAcquisto','R.Modello','P.NomeProdotto','P.DescrizioneProdotto','P.Conversione12', 'UM.UM', 'PRD.#Cicli as quantita')
            ->join('Dettagli_sugli_ordini as DSO', 'DSO.IDDettagliOrdini', '=', 'PRD.IDDettOrd')
            ->join('Dettagli_Master as DM','DM.idMaster','=','DSO.IDMaster')
            ->join('Ordini as O','O.IDOrdine','DM.IDOrdine')
            ->join('Prodotti as P','P.IDProdotto','=','PRD.IDArticolo')
            ->join('UM','UM.IDUM','=','DSO.IDUM')
            ->join('Risorse as R','R.IDRisorsa','=','PRD.IDRis')
            ->where('PRD.Confermato',1)
            ->where('PRD.Significativo',1)
            ->where('PRD.IdSchedaPrdOrdineAcc',0)
            ->Where(function ($query) use ($materialeBy) {
                if ($materialeBy)
                    $query->where('P.NomeProdotto', 'LIKE', '%' . $materialeBy . '%');
            })
            ->Where(function ($query) use ($olBy) {
                if ($olBy)
                    $query->Where('O.NumeroOrdineAcquisto', 'LIKE', '%' . $olBy . '%');
            })
            ->Where(function ($query) use ($umBy) {
                if ($umBy)
                    $query->Where('UM.UM', $umBy );
            })
            ->Where(function ($query) use ($fibreBy) {
                if ($fibreBy)
                    $query->Where('P.Conversione12', $fibreBy );
            })
            ->Where(function ($query) use ($noQuantitaBy) {
                if ($noQuantitaBy == 'true')
                    $query->where('PRD.#Cicli','>',0);
            })

            ->Where(function ($query) use ($dataBy) {
                if ($dataBy){
                    $dataBy = explode(' to ',$dataBy);
                    if(count($dataBy) == 2)
                        $query->whereBetween('PRD.DataOraInizio', [$dataBy[0].' 00:00:00:000',$dataBy[1].' 23:59:59:990']);
                    else
                        $query->whereDate('PRD.DataOraInizio', $dataBy);
                }
            })
            ->orderBy($sortByName, $orderBy) //order in descending order
            ->paginate($request->itemsPerPage);

        return response()->json($result);
    }
	
	public function DatiMacchina(Request $request)
    {

        $macchina = $request->get('macchina');
        $tipologia = $request->get('tipologia');
        $stato = $request->get('stato');
        $objs = DB::connection('sqlsrv_root_gp')
            ->table('STL_Info_Ordine_V')
            //->whereBetween('DataMisurazione', [date('Y-m-d H:i:s', strtotime('-5 minutes')), date('Y-m-d H:i:s')])
            ->Where(function ($query) use ($macchina) {
                if ($macchina)
                    $query->Where('MacchinaId', $macchina);
                else
                    $query->whereBetween('DataMisurazione', [date('Y-m-d H:i:s', strtotime('-5 minutes')), date('Y-m-d H:i:s')]);
            })
            ->Where(function ($query) use ($stato) {
                if ($stato == 'Fermo')
                    $query->whereNotNull('DescrizioneFermo')->whereNull('AF_DataOraFine');
            })
            ->Where(function ($query) use ($tipologia) {
                if ($tipologia)
                    $query->whereIn('MacchinaId',$this->getMacchine($tipologia));
            })
            ->orderBy('DataMisurazione', 'asc')
            //->orderBy('Macchina','asc')
            ->get();

        $result = [];
        $macchineId = [];
        foreach ($objs as $obj) {
            $macchineId[$obj->MacchinaId] = $obj->MacchinaId;
            $caratteristica = str_replace(" ", "_", $obj->Caratteristica);
            $old = (!empty($result[$obj->Macchina]['DatiMacchina'][$caratteristica]) ? $result[$obj->Macchina]['DatiMacchina'][$caratteristica] : 0);
            $result[$obj->Macchina]['DatiMacchina'][$caratteristica] = round($obj->ValoreMisurato, 2);
            $result[$obj->Macchina]['Macchina'] = $obj->Macchina;
            $result[$obj->Macchina]['MacchinaId'] = $obj->MacchinaId;
            $result[$obj->Macchina]['DatiMacchina']['quatroPuntoZero'] = true;
            $result[$obj->Macchina]['Ordine']['Ol'] = $obj->Ordine;
            $result[$obj->Macchina]['Ordine']['Prodotto'] = $obj->Prodotto;
            $result[$obj->Macchina]['Ordine']['Operatore'] = $obj->Operatore;
            $result[$obj->Macchina]['Ordine']['Fermo'] = $obj->DescrizioneFermo;
            $result[$obj->Macchina]['DatiMacchina']['UltimoDatoRicevuto'] = date('d-m-Y H:i:s', strtotime($obj->DataMisurazione));

            if (empty($result[$obj->Macchina]['DatiMacchina']['TotaleFermo']))
                $result[$obj->Macchina]['DatiMacchina']['TotaleFermo'] = $this->fermiProdottiMacchina($obj->MacchinaId, true);


            if (($caratteristica == 'Metri_Prodotti' || $caratteristica == 'Velocità_Linea')) {
                if (!is_null($obj->DescrizioneFermo) && is_null($obj->AF_DataOraFine))
                    $result[$obj->Macchina]['DatiMacchina']['Stato'] = $obj->DescrizioneFermo;
                elseif ($caratteristica == 'Metri_Prodotti' && $old < $obj->ValoreMisurato)
                    $result[$obj->Macchina]['DatiMacchina']['Stato'] = 'Run';
                elseif ($caratteristica == 'Metri_Prodotti' && $old >= $obj->ValoreMisurato)
                    $result[$obj->Macchina]['DatiMacchina']['Stato'] = 'Stop';
                elseif ($obj->ValoreMisurato > 0)
                    $result[$obj->Macchina]['DatiMacchina']['Stato'] = 'Run';
                else {
                    $result[$obj->Macchina]['DatiMacchina']['Stato'] = 'Stop';
                }

                if (empty($result[$obj->Macchina]['DatiMacchina']['TotaliMetiri']))
                    $result[$obj->Macchina]['DatiMacchina']['TotaliMetiri'] = round($this->metriProdottiMacchina($obj->MacchinaId, true), 3);//$this->metriProdottiMacchina($obj->MacchinaId);

            }
        }


        $objs = DB::connection('sqlsrv_root_gp')
            ->table('STL_Info_Ordine_V2')
            ->Where(function ($query) use ($macchina,$macchineId) {
                if ($macchina)
                    $query->Where('MacchinaId', $macchina);
                else
                    $query->whereNotIn('MacchinaId', $macchineId);
            })
            ->Where(function ($query) use ($tipologia) {
                if ($tipologia)
                    $query->whereIn('MacchinaId',$this->getMacchine($tipologia));
            })
            ->Where(function ($query) use ($stato) {
                if ($stato == 'Run'){
                    $query->whereNull('AP_DataOraFine')->whereNotNull('DescrizioneFermo')->whereNotNull('FermiCaloEfficienzaSec')
                        ->orWhereNull('AP_DataOraFine')->whereNull('DescrizioneFermo')->whereNull('FermiCaloEfficienzaSec');
                }
                else if ($stato == 'Fermo')
                    $query->whereNotNull('DescrizioneFermo')->whereNull('FermiCaloEfficienzaSec');

            })
            ->Where(function ($query) use ($tipologia, $macchina) {
                if (!$tipologia || !$macchina)
                    $query->where('AP_DataOraInizio', '>=', date('Y-m-d H:i:s', strtotime('-4 day')));
                else
                    $query->whereNull('AP_DataOraFine');
            })
            //->where('AP_DataOraInizio', '>=', date('Y-m-d H:i:s', strtotime('-2 day')))
            //->whereNull('AP_DataOraFine')
            ->orderBy('AP_DataOraInizio', 'asc')
            //->orderBy('Macchina','asc')
            ->get();

        foreach ($objs as $obj) {
            $result[$obj->Macchina]['DatiMacchina']['Velocità_Linea'] = null;
            $result[$obj->Macchina]['DatiMacchina']['Metri_Prodotti'] = $obj->AP_CicliAD;
            $result[$obj->Macchina]['Macchina'] = $obj->Macchina;
            $result[$obj->Macchina]['MacchinaId'] = $obj->MacchinaId;
            $result[$obj->Macchina]['DatiMacchina']['quatroPuntoZero'] = false;
            $result[$obj->Macchina]['Ordine']['Ol'] = $obj->Ordine;
            $result[$obj->Macchina]['Ordine']['Prodotto'] = $obj->Prodotto;
            $result[$obj->Macchina]['Ordine']['Fermo'] = $obj->DescrizioneFermo;
            $result[$obj->Macchina]['DatiMacchina']['UltimoDatoRicevuto'] = date('d-m-Y H:i:s', strtotime($obj->AP_DataOraInizio));

            if (empty($result[$obj->Macchina]['DatiMacchina']['TotaleFermo']))
                $result[$obj->Macchina]['DatiMacchina']['TotaleFermo'] = $this->fermiProdottiMacchina($obj->MacchinaId);

            if (is_null($obj->AP_DataOraFine) && !is_null($obj->DescrizioneFermo) && is_null($obj->FermiCaloEfficienzaSec))
                $result[$obj->Macchina]['DatiMacchina']['Stato'] = $obj->DescrizioneFermo;
            elseif (is_null($obj->AP_DataOraFine))
                $result[$obj->Macchina]['DatiMacchina']['Stato'] = 'Run';
            elseif (!is_null($obj->AP_DataOraFine))
                $result[$obj->Macchina]['DatiMacchina']['Stato'] = 'Stop';

            if (empty($result[$obj->Macchina]['DatiMacchina']['TotaliMetiri']))
                $result[$obj->Macchina]['DatiMacchina']['TotaliMetiri'] = ($obj->UMID != 8 ? round($this->metriProdottiMacchina($obj->MacchinaId, true), 3) : round($this->metriProdottiMacchina($obj->MacchinaId, true) / 1000, 3));

        }
        
        if($stato)
            $result = $this->checkStato($result, $stato);

        // Recupera velocita_minima dalla tabella machineries
        $macchineData = [];
        if (!empty($macchineId)) {
            try {
                $macchineData = DB::table('machineries')
                    ->whereIn('id_gp', array_keys($macchineId))
                    ->pluck('velocita_minima', 'id_gp')
                    ->toArray();
            } catch (\Exception $e) {
                // In caso di errore, usa array vuoto
                $macchineData = [];
            }
        }

        // Aggiunge velocita_minima ai risultati con controlli robusti
        foreach ($result as $macchina => $data) {
            if (!isset($data['DatiMacchina'])) {
                $result[$macchina]['DatiMacchina'] = [];
            }
            if (!isset($data['MacchinaId'])) {
                $result[$macchina]['DatiMacchina']['velocita_minima'] = 600;
                continue;
            }
            $macchinaId = $data['MacchinaId'];
            Log::info('DEBUG velocita_minima', [
                'macchinaId' => $macchinaId,
                'raw_value' => $macchineData[$macchinaId] ?? 'NOT_FOUND',
                'is_numeric' => isset($macchineData[$macchinaId]) ? is_numeric($macchineData[$macchinaId]) : false,
            ]);
            if (isset($macchineData[$macchinaId]) && is_numeric($macchineData[$macchinaId])) {
                $result[$macchina]['DatiMacchina']['velocita_minima'] = $macchineData[$macchinaId];
            } else {
                $result[$macchina]['DatiMacchina']['velocita_minima'] = 0;
            }
        }

        ksort($result);
        return response()->json($result);
    }

    public function DettaglioMacchina(Request $request)
    {
        $macchina = $request->get('macchina');
        $quatro = $request->get('quatroPuntoZero');
        $periodoDilter = $request->get('periodo');
        $select = json_decode($request->get('select'));
        $periodo = [date('Y-m-d 00:00:00'), date('Y-m-d H:i:s')];
        $result = [];

        if (!empty($select->dataDa) && $select->dataDa != $select->dataA) {
            $da = date("Y-m-d H:i:s", substr($select->dataDa, 0, 10));
            $a = date("Y-m-d H:i:s", substr($select->dataA, 0, 10));
            $periodo = [$da, $a];
        } elseif ($periodoDilter) {
            $d = explode(" to ", $periodoDilter);
            if (count($d) > 1)
                $periodo = [$d[0] . ' 00:00:00', $d[1] . ' 23:59:59'];
            else
                $periodo = [$periodoDilter . ' 00:00:00', $periodoDilter . ' 23:59:59'];
        }

        if ($quatro == 'false'){
            $minutes = 15;
            if(!empty($select->dataDa) && $select->dataDa - $select->dataA == -259200000){
                $minutes = 30;
            }elseif(!empty($select->dataDa) && $select->dataDa - $select->dataA == -604800000){
                $minutes = 60;
            }
            elseif(!empty($select->dataDa) && $select->dataDa - $select->dataA == -1296000000){
                $minutes = 90;
            }
            elseif(!empty($select->dataDa))
                $minutes = 120;
            $objs = DB::connection('sqlsrv_root_gp')
                ->table('STL_Produzione_Macchina')
                ->where('IDRisorsa', $macchina)
                ->whereBetween('DataInizio', $periodo)
                ->orderBy('DataInizio','asc')
                ->get();

            foreach ($objs as $obj){
                //$dataOraEvento = date('Y-m-d H:i:s', strtotime($obj->DataInizio));
                $dataOraFineEvento = (!is_null($obj->DataFine) ? strtotime(date('Y-m-d H:i:s', strtotime($obj->DataFine))) : strtotime(date('Y-m-d H:i:s')));
                if($obj->AF_DataOraInizio){
                    $dataOraInizioFermo = strtotime($obj->AF_DataOraInizio);
                    if($obj->AF_DataOraFine)
                        $dataOraFineFermo = strtotime($obj->AF_DataOraFine);
                    else
                        $dataOraFineFermo = strtotime(date('Y-m-d H:i:s'));
                }

                for($i = strtotime($obj->DataInizio); $i <= $dataOraFineEvento; $i = strtotime("+".$minutes." minutes",$i) ){
                    $result['Metri'][] = [date('Y-m-d H:i:s', $i), round($obj->Metri, 2), $obj->Ordine];
                    if(!empty($dataOraInizioFermo) && ($i >= $dataOraInizioFermo &&  $i <= $dataOraFineFermo))
                        $result['Fermi'][] = [date('Y-m-d H:i:s', $i), 2000,$obj->DescrizioneFermo];
                    else
                        $result['Fermi'][] = [date('Y-m-d H:i:s', $i), null,''];
                    $result['Linea'][] = [date('Y-m-d H:i:s', $i), null,''];
                    $result['Estrusione'][] = [date('Y-m-d H:i:s', $i), null,''];
                }

                $result['Metri'][] = [date('Y-m-d H:i:s', strtotime("+15 minutes",$i)), null,''];
                $result['Fermi'][] = [date('Y-m-d H:i:s', strtotime("+15 minutes",$i)), null,''];
                $result['Linea'][] = [date('Y-m-d H:i:s', strtotime("+15 minutes",$i)), null,''];
                $result['Estrusione'][] = [date('Y-m-d H:i:s', strtotime("+15 minutes",$i)), null,''];
            }
        }
        elseif (!empty($select->dataDa)) {
            switch ($select->dataDa - $select->dataA) {
                case 0:
                    $objs = DB::connection('sqlsrv_root_gp')
                        ->table('GP_NX_IC.dbo.CLN_EventiCOP_T AS DM')
                        ->join('Acd_Produzione_T AS P', 'P.AP_ID', 'DM.NoteMisurazione')
                        ->leftJoin('Risorse AS R', 'DM.Risorsa', 'R.IDRisorsa')
                        ->leftJoin('ACD_Fermi_T AS F', 'P.AP_ID', 'F.AF_FK_AcdProduzione')
                        ->leftJoin('Causali_Fermo AS CF', 'F.AF_FK_CausaleFermo', 'CF.IDCausaleFermo')
                        ->select('Caratteristica', 'DataMisurazione', 'ValoreMisurato', 'AF_DataOraInizio', 'AF_DataOraFine','DM.Ordine','CF.DescrizioneFermo')
                        ->whereBetween('DataMisurazione', $periodo)
                        ->where('R.IDRisorsa', $macchina)
                        ->whereNotNull('Prodotto')
                        ->groupBy( 'Caratteristica', 'DataMisurazione', 'ValoreMisurato', 'AF_DataOraInizio', 'AF_DataOraFine','DM.Ordine','CF.DescrizioneFermo')
                        ->orderBy('DataMisurazione', 'desc')
                        ->orderBy('Caratteristica', 'asc')

                        ->get();
                    break;
                case -2682000000:
                case -1296000000:
                case -604800000:
                case -259200000:
                    $objs = DB::connection('sqlsrv_root_gp')
                        ->table('GP_NX_IC.dbo.CLN_EventiCOP_T AS DM')
                        ->join('Acd_Produzione_T AS P', 'P.AP_ID', 'DM.NoteMisurazione')
                        ->leftJoin('Risorse AS R', 'DM.Risorsa', 'R.IDRisorsa')
                        ->leftJoin('ACD_Fermi_T AS F', 'P.AP_ID', 'F.AF_FK_AcdProduzione')
                        ->leftJoin('Causali_Fermo AS CF', 'F.AF_FK_CausaleFermo', 'CF.IDCausaleFermo')
                        ->select('Caratteristica', 'DataMisurazione', 'ValoreMisurato', 'AF_DataOraInizio', 'AF_DataOraFine','DM.Ordine','CF.DescrizioneFermo')
                        ->whereBetween('DataMisurazione', $periodo)
                        ->where('R.IDRisorsa', $macchina)
                        ->whereNotNull('Prodotto')
                        ->groupBy(DB::raw('DATEDIFF(MINUTE, 1000, DataMisurazione) / 60'), 'Caratteristica', 'DataMisurazione', 'ValoreMisurato', 'AF_DataOraInizio', 'AF_DataOraFine','DM.Ordine','CF.DescrizioneFermo')
                        ->orderBy('DataMisurazione', 'desc')
                        ->orderBy('Caratteristica', 'asc')

                        ->get();
                    break;
                default:
                    $objs = DB::connection('sqlsrv_root_gp')
                        ->table('GP_NX_IC.dbo.CLN_EventiCOP_T AS DM')
                        ->join('Acd_Produzione_T AS P', 'P.AP_ID', 'DM.NoteMisurazione')
                        ->leftJoin('Risorse AS R', 'DM.Risorsa', 'R.IDRisorsa')
                        ->leftJoin('ACD_Fermi_T AS F', 'P.AP_ID', 'F.AF_FK_AcdProduzione')
                        ->leftJoin('Causali_Fermo AS CF', 'F.AF_FK_CausaleFermo', 'CF.IDCausaleFermo')
                        ->select('Caratteristica', 'DataMisurazione', 'ValoreMisurato', 'AF_DataOraInizio', 'AF_DataOraFine','DM.Ordine','CF.DescrizioneFermo')
                        ->whereBetween('DataMisurazione', $periodo)
                        ->where('R.IDRisorsa', $macchina)
                        ->whereNotNull('Prodotto')
                        ->groupBy(DB::raw('DATEDIFF(MINUTE, 5000, DataMisurazione) / 60'), 'Caratteristica', 'DataMisurazione', 'ValoreMisurato', 'AF_DataOraInizio', 'AF_DataOraFine','DM.Ordine','CF.DescrizioneFermo')
                        ->orderBy('DataMisurazione', 'desc')
                        ->orderBy('Caratteristica', 'asc')

                        ->get();

            }
        } else {
            $objs = DB::connection('sqlsrv_root_gp')
                ->table('GP_NX_IC.dbo.CLN_EventiCOP_T AS DM')
                ->join('Acd_Produzione_T AS P', 'P.AP_ID', 'DM.NoteMisurazione')
                ->leftJoin('Risorse AS R', 'DM.Risorsa', 'R.IDRisorsa')
                ->leftJoin('ACD_Fermi_T AS F', 'P.AP_ID', 'F.AF_FK_AcdProduzione')
                ->leftJoin('Causali_Fermo AS CF', 'F.AF_FK_CausaleFermo', 'CF.IDCausaleFermo')
                ->select('Caratteristica', 'DataMisurazione', 'ValoreMisurato', 'AF_DataOraInizio', 'AF_DataOraFine','DM.Ordine','CF.DescrizioneFermo')
                ->whereBetween('DataMisurazione', $periodo)
                ->where('R.IDRisorsa', $macchina)
                ->whereNotNull('Prodotto')
                ->groupBy( 'Caratteristica', 'DataMisurazione', 'ValoreMisurato', 'AF_DataOraInizio', 'AF_DataOraFine','DM.Ordine','CF.DescrizioneFermo')
                ->orderBy('DataMisurazione', 'desc')
                ->orderBy('Caratteristica', 'asc')
                ->get();
        }



        $nRecord = $objs->count();
        $arr = [];
        if ($quatro == 'true')
            foreach ($objs as $key => $obj) {
                $caratteristica = str_replace(" ", "_", $obj->Caratteristica);
                $dataOraEvento = date('Y-m-d H:i:s', strtotime($obj->DataMisurazione));
                $test = date('Y-m-d H:i', strtotime($obj->DataMisurazione));
                $t = strtotime($dataOraEvento);
                $c = explode(":", $dataOraEvento);
                $minB = substr($c[1], 1, 1);
                $minA = substr($c[1], 0, 1);
                //$h = explode(" ", $c[0]);

                if ($nRecord > 900 && ($minB != 0 && $minB != 5)) {
                    continue;
                } elseif ($nRecord > 3548 && ($minA != 0 && $minB != 0))
                    continue;
                // elseif($nRecord > 6548 && ($h[1] != 1 && $h[1] != 4 && $h[1] != 8 && $h[1] != 12 && $h[1] != 16 && $h[1] != 20))
                //continue;
                //if(empty($arr[$t]))
                switch ($caratteristica) {
                    case 'Metri_Prodotti':
                        //if(empty( $arr[$t])){
                            $ordine = '';
                            $arr[$t]= $t;
                            if(!empty($obj->Ordine))
                                $ordine = explode("/",$obj->Ordine)[0];
                            $result['Metri'][] = [$dataOraEvento, ($obj->ValoreMisurato > 0 ? round($obj->ValoreMisurato, 2) : null), $obj->Ordine];

                            if (!is_null($obj->AF_DataOraInizio) && !is_null($obj->AF_DataOraFine)) {
                                if (!is_null($obj->AF_DataOraFine) && strtotime($obj->AF_DataOraFine) <= strtotime($dataOraEvento))
                                    $result['Fermi'][] = [$dataOraEvento, null];
                                elseif (strtotime($obj->AF_DataOraInizio) <= strtotime($dataOraEvento))
                                    $result['Fermi'][] = [$dataOraEvento, round(2000, 0),'Pippo'];
                                else
                                    $result['Fermi'][] = [$dataOraEvento, 2000];
                            }
                            elseif (!is_null($obj->AF_DataOraInizio) && is_null($obj->AF_DataOraFine))
                                $result['Fermi'][] = [$dataOraEvento, round(2000, 0),'Pluto'];
                            else
                                $result['Fermi'][] = [$dataOraEvento, null];
                       // }
                        break;
                    case 'Velocità_Linea':
                        if(!empty($arr[$t]))
                            $result['Linea'][] = [$dataOraEvento, ($obj->ValoreMisurato > 0 ? round($obj->ValoreMisurato, 2) : null)];
                       // $arr['Linea'][] = $t;
                        break;
                    case 'Velocità_Estrusore':
                        if(!empty($arr[$t]))
                            $result['Estrusione'][] = [$dataOraEvento, ($obj->ValoreMisurato > 0 ? round($obj->ValoreMisurato, 2) : null)];
                        //$arr['Estrusore'][] = $t;
                        break;
                    case 'Diametro':
                        if(empty($arr[$t]))
                            $result['Diametri'][] = [$dataOraEvento, ($obj->ValoreMisurato > 0 ? round($obj->ValoreMisurato, 2) : null)];
                        //$arr['Diametri'][] = $t;
                        break;
                }
            }
        ksort($result);
        return response()->json($result);
    }

    private function metriProdottiMacchina($macchina, $filter = null)
    {
        if (is_null($filter))
            $objs = DB::connection('sqlsrv_root_gp')
                ->table('STL_Info_Ordine_V')
                ->whereBetween('DataMisurazione', [date('Y-m-d H:i:s', strtotime('-5 minutes')), date('Y-m-d H:i:s')])
                ->where('MacchinaId', $macchina)
                ->whereNotNull('Prodotto')
                ->where('Caratteristica', 'Metri Prodotti')
                //->take(121)
                ->get()
                ->sum("ValoreMisurato");
        else
            $objs = DB::connection('sqlsrv_root_gp')
                ->table('Acd_Produzione_T')
                ->select('AP_CicliAD as ValoreMisurato')
                ->whereDate('AP_DataOraInizio', date('Y-m-d '))
                ->where('AP_FK_IDRisorsa', $macchina)
                //->take(121)
                ->get()
                ->sum("ValoreMisurato");

        return $objs;
    }

    private function fermiProdottiMacchina($macchina)
    {

        $minA = $minB = 0;
        $objs1 = DB::connection('sqlsrv_root_gp')
            ->table('ACD_Fermi_T AS F')
            ->leftJoin('Acd_Produzione_T AS P','F.AF_FK_AcdProduzione','P.AP_ID')
            ->select(DB::raw("DATEDIFF(minute, AF_DataOraInizio, AF_DataOraFine) AS Fermi"))
            ->whereBetween('F.AF_DataOraInizio', [date('Y-m-d 00:00:00:000'), date('Y-m-d H:i:s')])
            ->where('P.AP_FK_IDRisorsa', $macchina)
            ->whereNotNull('AF_DataOraInizio')
            ->whereNotNull('AF_DataOraFine')
            ->first();

        $objs2 = DB::connection('sqlsrv_root_gp')
            ->table('ACD_Fermi_T AS F')
            ->leftJoin('Acd_Produzione_T AS P','F.AF_FK_AcdProduzione','P.AP_ID')
            ->select(DB::raw("DATEDIFF(minute, AF_DataOraInizio, CURRENT_TIMESTAMP) AS Fermi"))
            ->whereBetween('F.AF_DataOraInizio', [date('Y-m-d 00:00:00:000'), date('Y-m-d H:i:s')])
            ->where('P.AP_FK_IDRisorsa', $macchina)
            ->whereNotNull('AF_DataOraInizio')
            ->whereNull('AF_DataOraFine')
            ->first();


        if(!empty($objs1->Fermi))
            $minA = $objs1->Fermi;
        if(!empty($objs2->Fermi))
            $minB = $objs2->Fermi;

        return date('G:i', mktime(0, $minA + $minB));
    }

    public function getMacchine($categoria)
    {
        $objs =  DB::table('machineries')->select('name_gp')->where('lavorazione',$categoria)->get();
        $res = [];
        foreach ($objs as $obj)
            $res[] = $obj->name_gp;

        return $res;
    }

    public function checkStato ($result, $stato)
    {
        foreach ($result as $macchina => $row){
            if($stato == 'Fermo'){
                if($row['DatiMacchina']['Stato'] == 'Run' || $row['DatiMacchina']['Stato'] == 'Stop')
                    unset($result[$macchina]);
            }
            elseif($row['DatiMacchina']['Stato'] != $stato)
                unset($result[$macchina]);
        }

        return $result;
    }
	
	public function exportBi(Request $request)
    {
        $name_file = date('dmY').'.xlsx';

        $export = new ProduzioneBi($request->tipologia,$request->gruppo, $request->data, $request->macchina,$request->materiale);
        
        return Excel::download($export, $name_file);
    }
	
	public function exportProduzione(Request $request)
    {
        $name_file = date('dmY').'.xlsx';

        $export = new Produzione($request->ol,$request->materiale, $request->data, $request->conversione,$request->um);

        return Excel::download($export, $name_file);

    }

    public function fabbisogni(Request $request)
    {
        $query = DB::connection('sqlsrv_gp')
            ->table('AGG_EXP_PRODUZIONE_FABB_TMP');

        $ordine = $request->get('ordine');
        $materiale = $request->get('materiale');
        $um = $request->get('um');
        $numFibre = $request->get('num_fibre');
        $data = $request->get('data');
        $noQuantita = $request->get('no_quantita');
        $idProduzione = $request->get('id_produzione');
        $sortBy = $request->get('sortBy');
        $orderBy = $request->get('orderBy');
        $itemsPerPage = $request->get('itemsPerPage', 10);

        if ($idProduzione)
            $query->where('IDProduzione', $idProduzione);
        if ($ordine)
            $query->where('Ordine', 'LIKE', '%' . $ordine . '%');
        if ($materiale)
            $query->where('cdProdotto', 'LIKE', '%' . $materiale . '%');
        if ($um)
            $query->where('cdUM', $um);
        if ($numFibre)
            $query->where('NumeroFibre', $numFibre);
        if ($data) {
            $dataArr = explode(' to ', $data);
            if (count($dataArr) == 2)
                $query->whereBetween('DataEsportazione', [$dataArr[0] . ' 00:00:00', $dataArr[1] . ' 23:59:59']);
            else
                $query->whereDate('DataEsportazione', $data);
        }
        //if ($noQuantita == 'true')
          //  $query->where('Qta', '>', 0);

        if ($sortBy && $orderBy)
            $query->orderBy($sortBy, $orderBy);
        else
            $query->orderBy('DataEsportazione', 'desc');

        $results = $query->paginate($itemsPerPage);
        $results->getCollection()->transform(function ($item) {
            return array_map(function ($value) {
                return is_string($value) ? mb_convert_encoding($value, 'UTF-8', 'Windows-1252') : $value;
            }, (array) $item);
        });

        return response()->json($results);
    }

    public function produzione(Request $request)
    {
        $ordine = $request->get('ordine');
        $esportato = $request->get('esportato');
        $messaggio = $request->get('messaggio');
        $dataEsportazione = $request->get('dataEsportazione');
        $dataMov = $request->get('dataMov');
        $sortBy = $request->get('sortBy');
        $orderBy = $request->get('orderBy');
        $itemsPerPage = $request->get('itemsPerPage', 10);


        $query = DB::connection('sqlsrv_gp')
            ->table('AGG_EXP_PRODUZIONE_TMP');

        if ($ordine)
            $query->where('Ordine', 'LIKE', $ordine . '%');
        if ($esportato !== null && $esportato !== '')
            $query->where('Esportato', $esportato);
        if ($messaggio)
            $query->where('MSG', 'LIKE', '%' . $messaggio . '%');
        if ($dataEsportazione)
            $query->whereDate('DataEsportazione', $dataEsportazione);
        if ($dataMov)
            $query->whereDate('DataMov', $dataMov);

        if ($sortBy && $orderBy)
            $query->orderBy($sortBy, $orderBy);
        else
            $query->orderBy('DataEsportazione', 'desc');


        $results = $query->paginate($itemsPerPage);
        $results->getCollection()->transform(function ($item) {
            return array_map(function ($value) {
                return is_string($value) ? mb_convert_encoding($value, 'UTF-8', 'Windows-1252') : $value;
            }, (array) $item);
        });

        return response()->json($results);
    }

    public function produzioneUpdate(Request $request)
    {
        $id = $request->get('id');
        $updateType = $request->get('update_type');
        $userName = auth()->user()->full_name ?? 'Sistema';

        try {
            if ($updateType === 'fabbisogni') {

                 DB::connection('sqlsrv_gp')->table('AGG_EXP_PRODUZIONE_FABB_TMP')
                     ->where('IDProduzione', $id)
                     ->update(['Esportato' => 0]);

                $ordine = DB::connection('sqlsrv_gp')->table('AGG_EXP_PRODUZIONE_TMP')
                    ->where('IDProduzione', $id)
                    ->value('Ordine');

                $this->sendUpdateNotification($id, $updateType, $userName, $ordine);

                return response()->json([
                    'success' => true,
                    'message' => 'Fabbisogni aggiornati con successo',
                ]);
            }
            elseif ($updateType === 'avanzamento_fabbisogni') {
                 DB::connection('sqlsrv_gp')->transaction(function () use ($id) {
                     DB::connection('sqlsrv_gp')->table('AGG_EXP_PRODUZIONE_FABB_TMP')
                         ->where('IDProduzione', $id)
                         ->update(['Esportato' => 2]);

                     DB::connection('sqlsrv_gp')->table('AGG_EXP_PRODUZIONE_TMP')
                         ->where('IDProduzione', $id)
                         ->update(['Esportato' => 0]);
                 });

                $ordine = DB::connection('sqlsrv_gp')->table('AGG_EXP_PRODUZIONE_TMP')
                    ->where('IDProduzione', $id)
                    ->value('Ordine');

                $this->sendUpdateNotification($id, $updateType, $userName, $ordine);

                return response()->json([
                    'success' => true,
                    'message' => 'Avanzamento e Fabbisogni aggiornati con successo',
                ]);
            }
            else {
                return response()->json([
                    'success' => false,
                    'message' => 'Tipo di update non valido',
                ], 400);
            }
        }
        catch (\Exception $e) {
            Log::error('Errore durante update produzione', [
                'id' => $id,
                'update_type' => $updateType,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Errore durante update: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function fabbisogniUpdate(Request $request)
    {
        $id = $request->get('id');
        $userName = auth()->user()->full_name ?? 'Sistema';

        try {
            DB::connection('sqlsrv_gp')->table('AGG_EXP_PRODUZIONE_FABB_TMP')
                ->where('Id', $id)
                ->update(['Esportato' => 0]);

            $ordine = DB::connection('sqlsrv_gp')->table('AGG_EXP_PRODUZIONE_FABB_TMP')
                ->where('Id', $id)
                ->value('Ordine');

            $this->sendUpdateNotification($id, 'fabbisogno_singolo', $userName, $ordine);

            return response()->json([
                'success' => true,
                'message' => 'Fabbisogno aggiornato con successo',
            ]);
        }
        catch (\Exception $e) {
            Log::error('Errore durante update fabbisogno', [
                'id' => $id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Errore durante update: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function sendUpdateNotification($id, $updateType, $userName, $ordine = null)
    {
        try {
            $users = \App\Models\Utility::users_notify(['prod_interscambio_update']);

            if (!empty($users)) {
                Mail::to($users)->send(new ProduzioneUpdate($id, $updateType, $userName, $ordine));
            }
        }
        catch (\Exception $e) {
            Log::error('Errore durante invio email notifica', [
                'id' => $id,
                'update_type' => $updateType,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function prodotti(Request $request)
    {
        $query = DB::connection('sqlsrv_gp')
            ->table('AGG_PRODOTTI_TMP');

        $materiale = $request->get('materiale');
        $sortBy = $request->get('sortBy');
        $orderBy = $request->get('orderBy');
        $itemsPerPage = $request->get('itemsPerPage', 10);

        if ($materiale)
            $query->where('cdProdotto', 'LIKE', '%' . $materiale . '%');

        if ($sortBy && $orderBy)
            $query->orderBy($sortBy, $orderBy);


        return response()->json($query->paginate($itemsPerPage));
    }

    public function ordini(Request $request)
    {
        $ordine = $request->get('ordine');
        $materiale = $request->get('materiale');
        $data = $request->get('data');
        $sortBy = $request->get('sortBy');
        $orderBy = $request->get('orderBy');
        $itemsPerPage = $request->get('itemsPerPage', 10);

        $query = DB::connection('sqlsrv_gp')
            ->table('AGG_MASTER_TMP');

        if ($ordine)
            $query->where('cdOrdine', 'LIKE', '%' . $ordine . '%');
        if ($materiale)
            $query->where('cdProdotto', 'LIKE', $materiale . '%');
        if ($data) {
            // Handle date range format: "2026-07-01 to 2026-07-09"
            if (strpos($data, ' to ') !== false) {
                $dateRange = explode(' to ', $data);
                $startDate = trim($dateRange[0]);
                $endDate = trim($dateRange[1]);
                $query->whereBetween('dtOrdine', [$startDate, $endDate]);
            }
            else {
                $query->where('dtOrdine', '>=', $data);
            }
        }

        if ($sortBy && $orderBy)
            $query->orderBy($sortBy, $orderBy);
        else
            $query->orderBy('cdOrdine', 'asc');

        $results = $query->paginate($itemsPerPage);
        $results->getCollection()->transform(function ($item) {
            return array_map(function ($value) {
                return is_string($value) ? mb_convert_encoding($value, 'UTF-8', 'Windows-1252') : $value;
            }, (array) $item);
        });

        return response()->json($results);
    }

    public function listaOrdini(Request $request)
    {
        $query = DB::connection('sqlsrv_gp')
            ->table('AGG_MASTER_TMP')
            ->select('cdOrdine')
            ->distinct();

        return response()->json($query->get());
    }

    public function tracciabilita(Request $request)
    {
        // con migliaia di lotti la count(*) + select dei join puo' superare i 30s di default
        set_time_limit(300);

        $lotto = $request->input('lotto');
        $ordine = $request->input('ordine');
        $tipoLotto = $request->input('tipo_lotto');
        $itemsPerPage = (int) $request->input('itemsPerPage', 15);
        $sortBy = $request->input('sortBy');
        $orderBy = $request->input('orderBy', 'asc');

        if (empty($lotto) && empty($ordine)) {
            return response()->json([
                'data' => [],
                'total' => 0,
                'message' => 'Specificare un lotto o un numero ordine per visualizzare i dati.',
            ]);
        }

        $query = DB::connection('sqlsrv_root_gp')
            ->table('Produzione as PRD')
            ->select(
                'LT.Lotto as LottoComponente',
                'P.NomeProdotto',
                'P.DescrizioneProdotto',
                'DM.NRigaOrd',
                'PRD.Testo1 as LottoProduzione',
                'PRD.DataOraInizio',
                'PRD.DataOraFine'
            )
            ->join('dbo.ProduzioneFabbisogniUtilizzati_T as FB', 'FB.PF_FK_Produzione', '=', 'PRD.IDProduzione')
            ->join('dbo.Lotto_Archivio as LT', 'LT.IdLotto', '=', 'FB.PF_FK_Lotto')
            ->join('Dettagli_sugli_ordini as DSO', 'DSO.IDDettagliOrdini', '=', 'PRD.IDDettOrd')
            ->join('Dettagli_Master as DM', 'DM.idMaster', '=', 'DSO.IDMaster')
            ->join('Prodotti as P', 'P.IDProdotto', '=', 'PRD.IDArticolo');

        if ($lotto) {
            $rawLotti = preg_split('/[\s,;\r\n\t]+/', $lotto, -1, PREG_SPLIT_NO_EMPTY);
            $rawLotti = array_values(array_unique(array_filter(array_map('trim', $rawLotti))));
            if (!empty($rawLotti)) {
                // SQL Server supporta max 2100 parametri bindati:
                // i valori vengono inline come letterali (escape apici)
                $lottoList = implode(',', array_map(function ($v) {
                    return "'" . str_replace("'", "''", $v) . "'";
                }, $rawLotti));
                $query->where(function ($q) use ($lottoList, $tipoLotto) {
                    if ($tipoLotto === 'componente') {
                        $q->whereRaw("LT.Lotto IN ($lottoList)");
                    } elseif ($tipoLotto === 'produzione') {
                        $q->whereRaw("PRD.Testo1 IN ($lottoList)");
                    } else {
                        $q->whereRaw("LT.Lotto IN ($lottoList)")
                          ->orWhereRaw("PRD.Testo1 IN ($lottoList)");
                    }
                });
            }
        }

        if ($ordine) {
            $rawOrdini = preg_split('/[\s,;\r\n\t]+/', $ordine, -1, PREG_SPLIT_NO_EMPTY);
            $rawOrdini = array_values(array_unique(array_filter(array_map('trim', $rawOrdini))));
            if (!empty($rawOrdini)) {
                $expandedOrdini = [];
                foreach ($rawOrdini as $ord) {
                    $clean = trim($ord);
                    if ($clean !== '') {
                        $expandedOrdini[] = $clean;
                        $unpadded = ltrim($clean, '0');
                        if ($unpadded !== '') {
                            $expandedOrdini[] = $unpadded;
                            $expandedOrdini[] = '0000' . $unpadded;
                        }
                    }
                }
                $expandedOrdini = array_values(array_unique($expandedOrdini));

                // stessa soluzione: letterali inline per evitare il limite dei 2100 parametri
                $ordineList = implode(',', array_map(function ($v) {
                    return "'" . str_replace("'", "''", $v) . "'";
                }, $expandedOrdini));
                $query->where(function ($q) use ($ordineList, $rawOrdini) {
                    $q->whereRaw("DM.NRigaOrd IN ($ordineList)");
                    if (count($rawOrdini) === 1) {
                        $single = reset($rawOrdini);
                        $q->orWhere('DM.NRigaOrd', 'LIKE', '%' . $single . '%');
                    }
                });
            }
        }

        if ($sortBy && $orderBy) {
            $query->orderBy($sortBy, $orderBy);
        } else {
            $query->orderBy('DM.NRigaOrd', 'desc');
        }

        $results = $query->paginate($itemsPerPage);

        $results->getCollection()->transform(function ($item) {
            return array_map(function ($value) {
                return is_string($value) ? mb_convert_encoding($value, 'UTF-8', 'Windows-1252') : $value;
            }, (array) $item);
        });

        return response()->json($results);
    }

    public function exportTracciabilita(Request $request)
    {
        set_time_limit(300);
        ini_set('memory_limit', '512M');

        $name_file = 'tracciabilita_' . date('Ymd_His') . '.xlsx';
        $export = new TracciabilitaExport(
            $request->input('lotto'),
            $request->input('ordine'),
            $request->input('tipo_lotto')
        );

        return Excel::download($export, $name_file);
    }

    public function exportFabbisogniOrdini(Request $request)
    {
        set_time_limit(300);
        ini_set('memory_limit', '512M');

        $name_file = 'fabbisogni_' . date('Ymd_His') . '.xlsx';
        $export = new FabbisogniOrdiniExport(
            $request->input('ordine')
        );

        return Excel::download($export, $name_file);
    }

    /**
     * Report velocita' media macchina per lista OL.
     * Per ogni record di Produzione calcola la media della caratteristica
     * 'Velocita' Linea' (STL_DatiMacchina_V) nell'intervallo
     * [DataOraInizio, DataOraFine] della lavorazione.
     */
    public function velocitaOrdini(Request $request)
    {
        set_time_limit(300);

        $ordine = $request->input('ordine');
        $macchina = $request->input('macchina');
        $itemsPerPage = (int) $request->input('itemsPerPage', 15);
        $sortBy = $request->input('sortBy');
        $orderBy = $request->input('orderBy', 'asc') === 'desc' ? 'desc' : 'asc';

        if (empty($ordine)) {
            return response()->json([
                'data' => [],
                'total' => 0,
                'message' => 'Specificare almeno un numero ordine per visualizzare i dati.',
            ]);
        }

        $query = $this->velocitaOrdiniQuery($ordine, $macchina);

        // whitelist delle colonne ordinabili (chiave frontend => colonna SQL)
        $sortable = [
            'NumeroOrdine'  => 'DM.NRigaOrd',
            'Macchina'      => 'R.Modello',
            'Prodotto'      => 'P.NomeProdotto',
            'DataOraInizio' => 'PRD.DataOraInizio',
            'DataOraFine'   => 'PRD.DataOraFine',
        ];

        if ($sortBy && isset($sortable[$sortBy])) {
            $query->orderBy($sortable[$sortBy], $orderBy);
        } else {
            $query->orderBy('DM.NRigaOrd', 'asc')->orderBy('PRD.DataOraInizio', 'asc');
        }

        $results = $query->paginate($itemsPerPage);

        // Velocità media calcolata in PHP solo per le righe della pagina corrente
        $this->attachVelocitaMedia($results->getCollection());

        $results->getCollection()->transform(function ($item) {
            return array_map(function ($value) {
                return is_string($value) ? mb_convert_encoding($value, 'UTF-8', 'Windows-1252') : $value;
            }, (array) $item);
        });

        return response()->json($results);
    }

    public function exportVelocitaOrdini(Request $request)
    {
        set_time_limit(300);
        ini_set('memory_limit', '512M');

        $name_file = 'velocita_ordini_' . date('Ymd_His') . '.xlsx';
        $export = new VelocitaOrdiniExport(
            $request->input('ordine'),
            $request->input('macchina')
        );

        return Excel::download($export, $name_file);
    }

    /**
     * Report velocita' media macchina filtrato per codice cavo
     * (P.NomeProdotto, match parziale LIKE) e periodo obbligatorio
     * su PRD.DataOraInizio.
     */
    public function velocitaCavo(Request $request)
    {
        set_time_limit(300);

        $cavo = trim((string) $request->input('cavo'));
        $periodo = $request->input('periodo');
        $macchina = $request->input('macchina');
        $itemsPerPage = (int) $request->input('itemsPerPage', 15);
        $sortBy = $request->input('sortBy');
        $orderBy = $request->input('orderBy', 'asc') === 'desc' ? 'desc' : 'asc';

        if ($cavo === '' || empty($periodo)) {
            return response()->json([
                'data' => [],
                'total' => 0,
                'message' => 'Specificare il codice cavo e il periodo per visualizzare i dati.',
            ]);
        }

        [$da, $a] = $this->parsePeriodo($periodo);

        $query = $this->velocitaOrdiniQuery(null, $macchina)
            ->where('P.NomeProdotto', 'LIKE', '%' . $cavo . '%')
            ->whereBetween('PRD.DataOraInizio', [$da, $a]);

        // whitelist delle colonne ordinabili (chiave frontend => colonna SQL)
        $sortable = [
            'NumeroOrdine'  => 'DM.NRigaOrd',
            'Macchina'      => 'R.Modello',
            'Prodotto'      => 'P.NomeProdotto',
            'DataOraInizio' => 'PRD.DataOraInizio',
            'DataOraFine'   => 'PRD.DataOraFine',
        ];

        if ($sortBy && isset($sortable[$sortBy])) {
            $query->orderBy($sortable[$sortBy], $orderBy);
        } else {
            $query->orderBy('P.NomeProdotto', 'asc')->orderBy('PRD.DataOraInizio', 'asc');
        }

        $results = $query->paginate($itemsPerPage);

        // Velocità media calcolata in PHP solo per le righe della pagina corrente
        $this->attachVelocitaMedia($results->getCollection());

        $results->getCollection()->transform(function ($item) {
            return array_map(function ($value) {
                return is_string($value) ? mb_convert_encoding($value, 'UTF-8', 'Windows-1252') : $value;
            }, (array) $item);
        });

        return response()->json($results);
    }

    public function exportVelocitaCavo(Request $request)
    {
        set_time_limit(300);
        ini_set('memory_limit', '512M');

        $periodo = $request->input('periodo');
        [$da, $a] = $periodo ? $this->parsePeriodo($periodo) : [null, null];

        $name_file = 'velocita_cavo_' . date('Ymd_His') . '.xlsx';
        $export = new VelocitaOrdiniExport(
            null,
            $request->input('macchina'),
            $request->input('cavo'),
            $da,
            $a
        );

        return Excel::download($export, $name_file);
    }

    /**
     * Elenco dei modelli macchina (Risorse.Modello) per il filtro del report velocita'.
     */
    public function velocitaMacchine()
    {
        $modelli = DB::connection('sqlsrv_root_gp')
            ->table('Risorse')
            ->whereNotNull('Modello')
            ->where('Modello', '<>', '')
            ->distinct()
            ->orderBy('Modello')
            ->pluck('Modello')
            ->map(function ($m) {
                return is_string($m) ? mb_convert_encoding(trim($m), 'UTF-8', 'Windows-1252') : $m;
            })
            ->values();

        return response()->json($modelli);
    }

    /**
     * Confronto velocita' media di una macchina tra due periodi.
     * Per ogni periodo restituisce KPI aggregati (media semplice, media pesata
     * sulla durata delle lavorazioni, max) e il dettaglio per lavorazione.
     */
    public function confrontoVelocita(Request $request)
    {
        set_time_limit(300);

        $macchina = $request->input('macchina');
        $periodoA = $request->input('periodo_a');
        $periodoB = $request->input('periodo_b');
        $ordine = $request->input('ordine');

        if (empty($macchina) || empty($periodoA) || empty($periodoB)) {
            return response()->json([
                'success' => false,
                'message' => 'Specificare la macchina e entrambi i periodi (formato: YYYY-MM-DD to YYYY-MM-DD).',
            ], 422);
        }

        [$aDa, $aA] = $this->parsePeriodo($periodoA);
        [$bDa, $bA] = $this->parsePeriodo($periodoB);

        $runPeriod = function ($da, $a) use ($ordine, $macchina) {
            $query = $this->velocitaOrdiniQuery($ordine, $macchina);
            $rows = $query->whereBetween('PRD.DataOraInizio', [$da, $a])
                ->orderBy('PRD.DataOraInizio', 'asc')
                ->get();
            return $this->attachVelocitaMedia($rows);
        };

        $recordsA = $runPeriod($aDa, $aA);
        $recordsB = $runPeriod($bDa, $bA);

        // Solo lavorazioni con telemetria valida (media > 0) entrano nel confronto:
        // righe senza campioni o con media 0 sono escluse da KPI e dettaglio
        $hasMedia = fn ($r) => is_numeric($r->VelocitaMedia) && (float) $r->VelocitaMedia > 0;
        $recordsA = $recordsA->filter($hasMedia)->values();
        $recordsB = $recordsB->filter($hasMedia)->values();

        $mapRow = function ($r, $periodo) {
            $arr = array_map(function ($v) {
                return is_string($v) ? mb_convert_encoding($v, 'UTF-8', 'Windows-1252') : $v;
            }, (array) $r);
            if (is_numeric($arr['VelocitaMedia'])) {
                $arr['VelocitaMedia'] = round((float) $arr['VelocitaMedia'], 2);
            }
            $arr['Periodo'] = $periodo;
            return $arr;
        };

        $kpi = function ($rows) {
            $lavorazioni = 0;
            $conVelocita = 0;
            $somma = 0.0;
            $sommaPesata = 0.0;
            $sommaDurata = 0;
            $max = null;
            foreach ($rows as $r) {
                $lavorazioni++;
                if (!is_numeric($r->VelocitaMedia)) {
                    continue;
                }
                $media = (float) $r->VelocitaMedia;
                $conVelocita++;
                $somma += $media;
                if ($max === null || $media > $max) {
                    $max = $media;
                }
                if (!empty($r->DataOraInizio)) {
                    $start = strtotime((string) $r->DataOraInizio);
                    $end = !empty($r->DataOraFine) ? strtotime((string) $r->DataOraFine) : time();
                    $durata = max(0, $end - $start);
                    if ($durata > 0) {
                        $sommaPesata += $media * $durata;
                        $sommaDurata += $durata;
                    }
                }
            }
            return [
                'lavorazioni' => $lavorazioni,
                'lavorazioni_con_velocita' => $conVelocita,
                'media' => $conVelocita > 0 ? round($somma / $conVelocita, 2) : null,
                'media_pesata' => $sommaDurata > 0 ? round($sommaPesata / $sommaDurata, 2) : null,
                'max' => $max !== null ? round($max, 2) : null,
            ];
        };

        return response()->json([
            'success' => true,
            'periodo_a' => [
                'kpi' => $kpi($recordsA),
                'records' => $recordsA->map(fn ($r) => $mapRow($r, 'A'))->values(),
            ],
            'periodo_b' => [
                'kpi' => $kpi($recordsB),
                'records' => $recordsB->map(fn ($r) => $mapRow($r, 'B'))->values(),
            ],
        ]);
    }

    /**
     * Intervallo flatpickr "YYYY-MM-DD to YYYY-MM-DD" => [da, a] datetime.
     * Con una sola data usa l'intera giornata.
     */
    private function parsePeriodo($p)
    {
        $parts = explode(' to ', trim((string) $p));
        if (count($parts) === 2) {
            return [$parts[0] . ' 00:00:00', $parts[1] . ' 23:59:59'];
        }
        return [$parts[0] . ' 00:00:00', $parts[0] . ' 23:59:59'];
    }

    /**
     * Query base condivisa tra anteprima ed export:
     * una riga per record di Produzione + media 'Velocita' Linea'.
     */
    private function velocitaOrdiniQuery($ordine, $macchina = null)
    {
        $query = DB::connection('sqlsrv_root_gp')
            ->table('Produzione as PRD')
            ->select(
                'DM.NRigaOrd as NumeroOrdine',
                'R.Modello as Macchina',
                'P.NomeProdotto as Prodotto',
                'P.DescrizioneProdotto',
                'PRD.IDRis',
                'PRD.DataOraInizio',
                'PRD.DataOraFine'
            )
            ->join('Dettagli_sugli_ordini as DSO', 'DSO.IDDettagliOrdini', '=', 'PRD.IDDettOrd')
            ->join('Dettagli_Master as DM', 'DM.idMaster', '=', 'DSO.IDMaster')
            ->join('Prodotti as P', 'P.IDProdotto', '=', 'PRD.IDArticolo')
            ->join('Risorse as R', 'R.IDRisorsa', '=', 'PRD.IDRis')
            ->where('PRD.Confermato', 1)
            ->where('PRD.Significativo', 1)
            ->where('PRD.IdSchedaPrdOrdineAcc', 0)
            ->where('PRD.#Cicli', '>', 0)
            ->when($macchina, function ($q) use ($macchina) {
                $q->where('R.Modello', $macchina);
            });

        $rawOrdini = preg_split('/[\s,;\r\n\t]+/', (string) $ordine, -1, PREG_SPLIT_NO_EMPTY);
        $rawOrdini = array_values(array_unique(array_filter(array_map('trim', $rawOrdini))));
        if (!empty($rawOrdini)) {
            $expandedOrdini = [];
            foreach ($rawOrdini as $ord) {
                $clean = trim($ord);
                if ($clean !== '') {
                    $expandedOrdini[] = $clean;
                    $unpadded = ltrim($clean, '0');
                    if ($unpadded !== '') {
                        $expandedOrdini[] = $unpadded;
                        $expandedOrdini[] = '0000' . $unpadded;
                    }
                }
            }
            $expandedOrdini = array_values(array_unique($expandedOrdini));

            // stessa soluzione usata in tracciabilita: letterali inline
            // per evitare il limite dei 2100 parametri bindati di SQL Server
            $ordineList = implode(',', array_map(function ($v) {
                return "'" . str_replace("'", "''", $v) . "'";
            }, $expandedOrdini));
            $query->where(function ($q) use ($ordineList, $rawOrdini) {
                $q->whereRaw("DM.NRigaOrd IN ($ordineList)");
                if (count($rawOrdini) === 1) {
                    $single = reset($rawOrdini);
                    $q->orWhere('DM.NRigaOrd', 'LIKE', '%' . $single . '%');
                }
            });
        }

        return $query;
    }

    /**
     * Calcola la velocita' media ('Velocità Linea' da STL_DatiMacchina_V)
     * per ogni riga di Produzione, con UNA sola query di telemetria
     * sul range [min inizio, max fine] dei record passati.
     * Imposta $row->VelocitaMedia (float) oppure null se senza campioni
     * validi o media <= 0. I campioni sotto machineries.velocita_minima
     * (join via id_gp = IDRisorsa) vengono scartati prima della media.
     */
    private function attachVelocitaMedia($rows)
    {
        $items = $rows instanceof \Illuminate\Support\Collection ? $rows : collect($rows);
        if ($items->isEmpty()) {
            return $items;
        }

        $idRisorse = $items->pluck('IDRis')->filter()->unique()
            ->map(fn ($id) => (string) $id)->values()->all();

        // Soglia di velocita' per risorsa: i campioni telemetrici sotto
        // velocita_minima (machineries.id_gp = IDRisorsa GP) non contano nella media
        $velMin = [];
        try {
            $velMin = DB::table('machineries')
                ->whereIn('id_gp', $idRisorse)
                ->pluck('velocita_minima', 'id_gp')
                ->all();
        } catch (\Exception $e) {
            $velMin = [];
        }

        $minInizio = null;
        $maxFine = 0;
        foreach ($items as $r) {
            if (empty($r->DataOraInizio)) {
                continue;
            }
            $s = strtotime((string) $r->DataOraInizio);
            $e = !empty($r->DataOraFine) ? strtotime((string) $r->DataOraFine) : time();
            $minInizio = $minInizio === null ? $s : min($minInizio, $s);
            $maxFine = max($maxFine, $e);
        }

        if (empty($idRisorse) || $minInizio === null) {
            foreach ($items as $r) {
                $r->VelocitaMedia = null;
            }
            return $items;
        }

        // Una sola lettura della telemetria (replica di STL_DatiMacchina_V
        // senza il CONVERT(INT) che va in overflow), bucketizzata per risorsa
        $tele = GpDatiMacchinaService::query()
            ->select('IDRisorsa', 'DataRegistrazione', 'ValoreRegistrato')
            ->where('Caratteristica', 'Velocità Linea')
            ->whereIn('IDRisorsa', $idRisorse)
            ->whereBetween('DataRegistrazione', [
                date('Y-m-d H:i:s', $minInizio),
                date('Y-m-d H:i:s', $maxFine),
            ])
            ->get();

        $buckets = [];
        foreach ($tele as $t) {
            $ts = strtotime((string) $t->DataRegistrazione);
            if (!is_numeric($t->ValoreRegistrato)) {
                continue;
            }
            $buckets[(string) $t->IDRisorsa][] = [$ts, (float) $t->ValoreRegistrato];
        }

        foreach ($items as $r) {
            $r->VelocitaMedia = null;
            if (empty($r->DataOraInizio)) {
                continue;
            }
            $s = strtotime((string) $r->DataOraInizio);
            $e = !empty($r->DataOraFine) ? strtotime((string) $r->DataOraFine) : time();
            $soglia = $velMin[(string) $r->IDRis] ?? null;
            $soglia = is_numeric($soglia) ? (float) $soglia : null;
            $sum = 0.0;
            $count = 0;
            foreach ($buckets[(string) $r->IDRis] ?? [] as [$ts, $v]) {
                if ($ts >= $s && $ts <= $e && ($soglia === null || $v >= $soglia)) {
                    $sum += $v;
                    $count++;
                }
            }
            if ($count > 0) {
                $media = $sum / $count;
                if ($media > 0) {
                    $r->VelocitaMedia = round($media, 4);
                }
            }
        }

        return $items;
    }
}
