<?php

namespace App\Http\Controllers;

use App\Models\Gp;
use App\Models\PlantCost;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PlantCostController extends Controller
{
    /**
     * Definizione righe griglia OFC (porting da OLF PlantCostController::list).
     * I tre valori di produzione sono readonly: arrivano da GP
     * (Gp::totaleDatiProduzione) e non sono piu' inseriti a mano.
     */
    private const COLUMNS_OF = [
        ['col' => 'of_ckm_production', 'title' => 'Ckm Production', 'type' => 'km', 'readonly' => true, 'gp' => true],
        ['col' => 'of_kfkm_production', 'title' => 'Kfkm Production', 'type' => 'KfKm', 'readonly' => true, 'gp' => true],
        ['col' => 'of_manpower_cost_op', 'title' => 'Manpower Cost Op', 'type' => '€'],
        ['col' => 'of_manpower_cost_temp', 'title' => 'Manpower Cost Op SM', 'type' => '€'],
        ['col' => 'of_manpower_cost_sup', 'title' => 'Manpower Cost Sup', 'type' => '€'],
        ['col' => 'manpower_cost_sup_temp', 'title' => 'Manpower Cost Sup SM', 'type' => '€'],
        ['col' => 'of_eletric_power', 'title' => 'Eletric Power', 'type' => '€'],
        ['col' => 'kwh', 'title' => 'Kwh', 'type' => 'Kwh'],
        ['col' => 'of_machine_spares', 'title' => 'Machine Spares', 'type' => '€'],
        ['col' => 'of_utility_cost', 'title' => 'Utility Cost (Methane)', 'type' => '€'],
        ['col' => 'smc', 'title' => 'Smc', 'type' => 'Smc'],
        ['col' => 'manodopera', 'title' => 'Costo Manodopera', 'type' => '€'],
        ['col' => 'packaging', 'title' => 'Costo Imballaggi', 'type' => '€'],
        ['col' => 'shipping', 'title' => 'Costo Spedizioni', 'type' => '€'],
        ['col' => 'of_employe_ofc', 'title' => 'Employe Ofc', 'type' => ''],
        ['col' => 'of_eff_sheathing', 'title' => 'Eff Sheathing', 'type' => '%', 'readonly' => true],
        ['col' => 'of_eff_stranding', 'title' => 'Eff Stranding', 'type' => '%', 'readonly' => true],
        ['col' => 'of_eff_buffering', 'title' => 'Eff Buffering', 'type' => '%', 'readonly' => true],
        ['col' => 'of_ftr', 'title' => 'Ftr', 'type' => '%', 'readonly' => true],
        ['col' => 'of_scrap', 'title' => 'Scrap %', 'type' => '%', 'readonly' => true],
        ['col' => 'of_excess_material', 'title' => 'Excess Material', 'type' => ''],
        ['col' => 'of_total', 'title' => 'TOTAL in Euro', 'type' => '€', 'readonly' => true, 'total' => true],
        ['col' => 'of_ckm_cost', 'title' => 'Per Ckm Cost in Euro', 'type' => '€', 'readonly' => true],
        ['col' => 'of_cmk_employee', 'title' => 'Per Employee Ckm', 'type' => '', 'readonly' => true],
    ];

    private const COLUMNS_CC = [
        ['col' => 'cc_ckm_production', 'title' => 'Ckm Production', 'type' => 'km', 'readonly' => true, 'gp' => true],
        ['col' => 'cc_kg', 'title' => 'Kg Impiegati', 'type' => 'kg'],
        ['col' => 'cc_manpower_cost_op', 'title' => 'Manpower Cost Op', 'type' => '€'],
        ['col' => 'cc_manpower_cost_temp', 'title' => 'Manpower Cost Op SM', 'type' => '€'],
        ['col' => 'cc_manpower_cost_sup', 'title' => 'Manpower Cost Sup', 'type' => '€'],
        ['col' => 'cc_eletric_power', 'title' => 'Eletric Power', 'type' => '€'],
        ['col' => 'cc_machine_spares', 'title' => 'Machine Spares', 'type' => '€'],
        ['col' => 'cc_utility_cost', 'title' => 'Utility Cost (Methane)', 'type' => '€'],
        ['col' => 'cc_employe_cc', 'title' => 'Employe cc', 'type' => ''],
        ['col' => 'cc_eff_sheathing', 'title' => 'Eff Sheathing', 'type' => '%'],
        ['col' => 'cc_eff_stranding', 'title' => 'Eff Stranding', 'type' => '%'],
        ['col' => 'cc_ftr', 'title' => 'Ftr', 'type' => '%'],
        ['col' => 'cc_scrap', 'title' => 'Scrap %', 'type' => '%'],
        ['col' => 'cc_excess_material', 'title' => 'Excess Material', 'type' => ''],
        ['col' => 'primary_well', 'title' => 'Pozzo 1 m³', 'type' => ''],
        ['col' => 'secondary_well', 'title' => 'Pozzo 2 m³', 'type' => ''],
        ['col' => 'recirculation', 'title' => 'Riciclo m³', 'type' => ''],
        ['col' => 'cc_total', 'title' => 'TOTAL in Euro', 'type' => '€', 'readonly' => true, 'total' => true],
        ['col' => 'cc_ckm_cost', 'title' => 'Per Ckm Cost in Euro', 'type' => '€', 'readonly' => true],
        ['col' => 'cc_cmk_employee', 'title' => 'Per Employee Ckm', 'type' => '', 'readonly' => true],
    ];

    /**
     * Righe delle due griglie per il mese richiesto.
     * Se la riga mese non esiste la crea (ereditando manodopera dall'ultimo
     * mese valorizzato) e popola i valori di produzione da GP.
     */
    public function list(Request $request)
    {
        $request->validate([
            'periodo' => 'required|date_format:Y-m',
            'type' => 'required|in:of,cc',
        ]);

        [$anno, $mese] = explode('-', $request->periodo);

        $row = PlantCost::firstOrNew(['month' => (int) $mese, 'year' => (int) $anno]);
        if (!$row->exists) {
            $row->data_creazione = "$anno-$mese-01";

            $last = PlantCost::where('manodopera', '>', 0)
                ->orderByDesc('data_creazione')
                ->first();
            $row->manodopera = $last->manodopera ?? 0;
            $row->save();
        }

        $this->syncFromGp($row);

        $columns = $request->type === 'cc' ? self::COLUMNS_CC : self::COLUMNS_OF;

        $result = [];
        foreach ($columns as $col) {
            $name = $col['col'];
            $result[] = [
                'id' => $row->id,
                'column' => $name,
                'title' => $col['title'],
                'value' => $row->$name,
                'readonly' => $col['readonly'] ?? false,
                'total' => $col['total'] ?? false,
                'gp' => $col['gp'] ?? false,
                'type_value' => $col['type'] ?? '',
            ];
        }

        return response()->json($result);
    }

    /**
     * Update di una singola cella + ricalcolo a cascata (porting OLF ::edit).
     */
    public function edit(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
            'column' => 'required|string',
            'value' => 'required',
        ]);

        $obj = PlantCost::find($request->id);
        if (!$obj)
            return response()->json(['success' => false, 'message' => 'Record non trovato'], 404);

        $column = $request->column;
        if (!in_array($column, $this->editableColumns(), true))
            return response()->json(['success' => false, 'message' => 'Colonna non editabile'], 422);

        $value = str_replace(',', '.', (string) $request->value);
        if (!is_numeric($value))
            return response()->json(['success' => false, 'message' => 'Valore non numerico'], 422);

        $obj->$column = (float) $value;
        $obj->recalc($column);
        $obj->save();

        return response()->json(['success' => true, 'obj' => $obj]);
    }

    /**
     * Ricalcolo manuale cc_kg dai movimenti di magazzino (solo super admin).
     */
    public function recalcKg(Request $request)
    {
        if (mb_strtolower((string) Auth::user()->role) !== 'super admin')
            return response()->json(['success' => false, 'message' => 'Non autorizzato'], 403);

        $request->validate([
            'periodo' => 'required|date_format:Y-m',
        ]);

        PlantCost::syncCcKgFromMovements([$request->periodo]);

        [$anno, $mese] = explode('-', $request->periodo);
        $cc_kg = PlantCost::where('month', (int) $mese)
            ->where('year', (int) $anno)
            ->value('cc_kg');

        return response()->json(['success' => true, 'cc_kg' => $cc_kg]);
    }

    /**
     * Colonne editabili = tutte quelle non readonly delle due griglie.
     */
    private function editableColumns(): array
    {
        $cols = [];
        foreach ([self::COLUMNS_OF, self::COLUMNS_CC] as $defs) {
            foreach ($defs as $col) {
                if (empty($col['readonly']))
                    $cols[] = $col['col'];
            }
        }

        return $cols;
    }

    /**
     * Sincronizza i valori di produzione del mese da GP:
     *  - of_ckm_production / of_kfkm_production <- totaleDatiProduzione('sf')
     *  - cc_ckm_production                     <- totaleDatiProduzione('f')
     * cc_kg resta manuale (non esiste in GP).
     * In caso di GP non raggiungibile lascia i valori esistenti.
     */
    private function syncFromGp(PlantCost $row): void
    {
        try {
            $ultimoGiorno = date('t', strtotime("$row->year-$row->month-01"));
            $range = ["$row->year-$row->month-01", "$row->year-$row->month-$ultimoGiorno"];

            $ofc = Gp::totaleDatiProduzione('sf', $range);
            $cc = Gp::totaleDatiProduzione('f', $range);
        }
        catch (\Throwable $e) {
            return;
        }

        // totaleDatiProduzione ritorna un oggetto se il range copre un solo mese
        $ofc = $ofc instanceof \Illuminate\Support\Collection ? $ofc->first() : $ofc;
        $cc = $cc instanceof \Illuminate\Support\Collection ? $cc->first() : $cc;

        $row->of_ckm_production = round((float) ($ofc->quantita ?? 0), 2);
        $row->of_kfkm_production = round((float) ($ofc->fkm ?? 0) / 1000, 2);
        $row->cc_ckm_production = round((float) ($cc->quantita ?? 0), 2);

        if ($row->isDirty()) {
            // ricalcola i costi al ckm se la produzione e' cambiata
            $row->recalc('of_ckm_production');
            $row->recalc('cc_ckm_production');
            $row->save();
        }
    }
}
