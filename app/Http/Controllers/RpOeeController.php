<?php

namespace App\Http\Controllers;

use App\Models\PlantCost;
use App\Models\RpOeeAvailability;
use App\Models\RpOeeDepartment;
use App\Models\RpOeeKm;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RpOeeController extends Controller
{
    /**
     * Configurazione reparti/macchine/team per il frontend.
     */
    public function config()
    {
        return response()->json([
            'departments' => config('report_oee.departments'),
            'teams' => config('report_oee.teams'),
            'weeks' => config('report_oee.weeks'),
        ]);
    }

    /**
     * Righe availability per reparto e periodo (YYYY-MM).
     * Se non ci sono righe per il periodo le genera dalla config macchine/team.
     */
    public function availability(Request $request)
    {
        [$year, $month] = $this->periodo($request);
        $reference = $request->get('operation');

        $rows = RpOeeAvailability::where('reference', $reference)
            ->where('month', $month)
            ->where('year', $year)
            ->orderBy('machinery')
            ->get();

        if ($rows->isEmpty())
            $rows = $this->seedAvailability($reference, $month, $year);
        elseif ($rows->contains(fn ($r) => $r->team !== null))
            $rows = $this->consolidateToMachines($reference, $month, $year);

        return response()->json(['objs' => $rows]);
    }

    /**
     * Genera le righe del mese da config (una per macchina, availability
     * non è più per turno).
     */
    private function seedAvailability(string $reference, int $month, int $year)
    {
        foreach (config("report_oee.departments.{$reference}.machines", []) as $machine) {
            RpOeeAvailability::firstOrCreate([
                'reference' => $reference,
                'machinery' => $machine,
                'team' => null,
                'month' => $month,
                'year' => $year,
            ]);
        }

        return RpOeeAvailability::where('reference', $reference)
            ->where('month', $month)
            ->where('year', $year)
            ->orderBy('machinery')
            ->get();
    }

    /**
     * Consolida le righe storiche per-turno (team valorizzato) in una riga
     * per macchina, mediando le settimane. Idempotente: gira solo se ci
     * sono ancora righe con team.
     */
    private function consolidateToMachines(string $reference, int $month, int $year)
    {
        $rows = RpOeeAvailability::where('reference', $reference)
            ->where('month', $month)
            ->where('year', $year)
            ->get();

        foreach ($rows->groupBy('machinery') as $machine => $machineRows) {
            $data = [];
            foreach (['week_1', 'week_2', 'week_3', 'week_4', 'week_5', 'av'] as $field) {
                $values = $machineRows->pluck($field)->filter(fn ($v) => $v !== null && (float) $v != 0);
                $data[$field] = $values->count() ? round($values->avg(), 1) : null;
            }

            RpOeeAvailability::updateOrCreate(
                ['reference' => $reference, 'machinery' => $machine, 'team' => null, 'month' => $month, 'year' => $year],
                $data
            );
        }

        RpOeeAvailability::where('reference', $reference)
            ->where('month', $month)
            ->where('year', $year)
            ->whereNotNull('team')
            ->delete();

        return RpOeeAvailability::where('reference', $reference)
            ->where('month', $month)
            ->where('year', $year)
            ->orderBy('machinery')
            ->get();
    }

    /**
     * Aggiorna una riga availability (settimane) e ricalcola la media.
     * Propaga la media reparto su plant_costs.of_eff_*.
     */
    public function updateAvailability(Request $request)
    {
        $row = RpOeeAvailability::findOrFail($request->id);

        foreach (['week_1', 'week_2', 'week_3', 'week_4', 'week_5'] as $week) {
            if ($request->has($week))
                $row->$week = $request->input($week) === '' ? null : (float) $request->input($week);
        }

        $row->recomputeAv();
        $row->save();

        $this->propagateEfficiency($row->reference, $row->month, $row->year);

        return response()->json(['success' => true, 'obj' => $row]);
    }

    /**
     * Valori reparto (performance_rate, ftr) per il periodo.
     */
    public function departments(Request $request)
    {
        [$year, $month] = $this->periodo($request);

        $rows = RpOeeDepartment::where('month', $month)
            ->where('year', $year)
            ->get();

        // genera righe mancanti per i reparti attivi
        foreach (array_keys(config('report_oee.departments')) as $reference) {
            if (!$rows->firstWhere('reference', $reference)) {
                $rows->push(RpOeeDepartment::firstOrCreate(
                    ['reference' => $reference, 'month' => $month, 'year' => $year]
                ));
            }
        }

        return response()->json(['objs' => $rows->sortBy('reference')->values()]);
    }

    /**
     * Aggiorna performance_rate o ftr di un reparto.
     * Propaga ftr medio su plant_costs.of_ftr.
     */
    public function updateDepartment(Request $request)
    {
        $row = RpOeeDepartment::findOrFail($request->id);
        $field = $request->get('field');

        if (!in_array($field, ['performance_rate', 'ftr'], true))
            return response()->json(['success' => false, 'message' => 'Campo non valido'], 422);

        $value = $request->input('value');
        $row->$field = $value === '' || $value === null ? null : (float) $value;
        $row->save();

        if ($field === 'ftr')
            $this->propagateFtr($row->month, $row->year);

        return response()->json(['success' => true, 'obj' => $row]);
    }

    /**
     * Valori impianto Kf Km / Ckm (target + settimane) per il periodo.
     */
    public function kms(Request $request)
    {
        [$year, $month] = $this->periodo($request);

        $rows = RpOeeKm::where('month', $month)
            ->where('year', $year)
            ->get();

        foreach (['kfkm', 'ckm'] as $metric) {
            if (!$rows->firstWhere('metric', $metric)) {
                $rows->push(RpOeeKm::firstOrCreate(
                    ['metric' => $metric, 'month' => $month, 'year' => $year]
                ));
            }
        }

        return response()->json(['objs' => $rows->sortBy('metric')->values()]);
    }

    /**
     * Aggiorna target o una settimana di una riga kfkm/ckm.
     */
    public function updateKm(Request $request)
    {
        $row = RpOeeKm::findOrFail($request->id);
        $field = $request->get('field');

        if (!in_array($field, ['target', 'week_1', 'week_2', 'week_3', 'week_4', 'week_5'], true))
            return response()->json(['success' => false, 'message' => 'Campo non valido'], 422);

        $value = $request->input('value');
        $row->$field = $value === '' || $value === null ? null : (float) $value;
        $row->save();

        return response()->json(['success' => true, 'obj' => $row]);
    }

    /**
     * Dati grafici per un reparto (equivalente vecchio get_gh):
     * - serie week_1..5 per macchina
     * - media av per macchina
     * - eff% media per team
     */
    public function chartDepartment(Request $request)
    {
        [$year, $month] = $this->periodo($request);
        $reference = $request->get('operation');

        $rows = RpOeeAvailability::where('reference', $reference)
            ->where('month', $month)
            ->where('year', $year)
            ->whereNotNull('machinery')
            ->orderBy('machinery')
            ->get();

        $categories = $rows->pluck('machinery')->unique()->values();

        $weekSeries = [];
        for ($w = 1; $w <= 5; $w++) {
            $data = [];
            foreach ($categories as $machine) {
                $machineRows = $rows->where('machinery', $machine)->pluck("week_{$w}")->filter()->all();
                $data[] = count($machineRows) ? round(array_sum($machineRows) / count($machineRows), 1) : null;
            }
            $weekSeries[] = ['name' => "Week {$w}", 'data' => $data];
        }

        // media per macchina (media degli av dei team)
        $avData = [];
        foreach ($categories as $machine) {
            $avs = $rows->where('machinery', $machine)->pluck('av')->filter()->all();
            $avData[] = count($avs) ? round(array_sum($avs) / count($avs), 1) : null;
        }

        return response()->json([
            'series' => $weekSeries,
            'categories' => $categories,
            'av' => ['name' => 'Eff %', 'data' => $avData],
        ]);
    }

    /**
     * Performance rate del reparto per il grafico orizzontale (ex get_gh_av).
     */
    public function chartDepartmentRate(Request $request)
    {
        [$year, $month] = $this->periodo($request);
        $reference = $request->get('operation');

        $row = RpOeeDepartment::where('reference', $reference)
            ->where('month', $month)
            ->where('year', $year)
            ->first();

        return response()->json([
            'categories' => [$reference],
            'data' => [$row->performance_rate ?? 0],
        ]);
    }

    /**
     * Grafici Plant OEE (equivalente vecchio get_plant):
     * singolo mese — barre per team / reparto con Av e Total.
     */
    public function chartPlant(Request $request)
    {
        [$year, $month] = $this->periodo($request);

        // reparti ordinati per label come nel vecchio report (Buffering, Jacketing, Stranding)
        $deptLabels = [];
        foreach (config('report_oee.departments') as $ref => $dept)
            $deptLabels[$ref] = $dept['label'];
        asort($deptLabels);

        $references = array_keys($deptLabels);

        $rows = RpOeeAvailability::where('month', $month)
            ->where('year', $year)
            ->whereIn('reference', $references)
            ->whereNotNull('machinery')
            ->get();

        $deptRows = RpOeeDepartment::where('month', $month)
            ->where('year', $year)
            ->whereIn('reference', $references)
            ->get()
            ->keyBy('reference');

        // barre per reparto: runtime, eff avg, ftr, oee
        $deptCategories = array_values($deptLabels);
        $runtimeData = [];
        $effData = [];
        $ftrData = [];
        $oeeData = [];
        $perfSum = 0;
        $ftrSum = 0;
        $deptCount = 0;

        foreach ($deptLabels as $ref => $label) {
            $avs = $rows->where('reference', $ref)->pluck('av')->filter();
            $avDept = $avs->count() ? $avs->avg() : 0;
            $perf = (float) ($deptRows[$ref]->performance_rate ?? 0);
            $ftr = (float) ($deptRows[$ref]->ftr ?? 0);

            $runtimeData[] = round($perf, 1);
            $effData[] = round($avDept, 1);
            $ftrData[] = round($ftr, 1);
            $oeeData[] = round($avDept * $perf * $ftr / 10000, 1);

            $perfSum += $perf;
            $ftrSum += $ftr;
            $deptCount++;
        }

        // barra Av: media impianto di tutte le availability
        $avsAll = $rows->pluck('av')->filter();
        $avPlant = $avsAll->count() ? $avsAll->avg() : 0;

        // barra Total OEE: av impianto x media perf x media ftr
        $perfAvg = $deptCount ? $perfSum / $deptCount : 0;
        $ftrAvg = $deptCount ? $ftrSum / $deptCount : 0;

        return response()->json([
            'runtime' => ['categories' => $deptCategories, 'data' => $runtimeData],
            'eff' => [
                'categories' => array_merge($deptCategories, ['Av']),
                'data' => array_merge($effData, [round($avPlant, 1)]),
            ],
            'ftr' => ['categories' => $deptCategories, 'data' => $ftrData],
            'oee' => [
                'categories' => array_merge($deptCategories, ['Total']),
                'data' => array_merge($oeeData, [round($avPlant * $perfAvg * $ftrAvg / 10000, 1)]),
            ],
        ]);
    }

    /**
     * Tab Target (equivalente vecchio report): Kf Km e Ckm del mese
     * confrontati col rispettivo target.
     */
    public function chartTarget(Request $request)
    {
        [$year, $month] = $this->periodo($request);

        $metrics = ['kfkm' => 'Kf Km', 'ckm' => 'Ckm'];
        $out = [];

        foreach ($metrics as $metric => $label) {
            $row = RpOeeKm::where('metric', $metric)
                ->where('month', $month)
                ->where('year', $year)
                ->first();

            $actual = $row
                ? round((float) $row->week_1 + (float) $row->week_2 + (float) $row->week_3 + (float) $row->week_4 + (float) $row->week_5)
                : 0;

            $out[$metric] = [
                'categories' => [$label],
                'actual' => [$actual],
                'target' => [$row ? round((float) ($row->target ?? 0)) : 0],
            ];
        }

        return response()->json($out);
    }

    /**
     * Efficienza media reparto su plant_costs.of_eff_*.
     */
    private function propagateEfficiency(string $reference, int $month, int $year): void
    {
        $field = config("report_oee.plant_cost_eff_map.{$reference}");
        if (empty($field))
            return;

        $avg = RpOeeAvailability::where('reference', $reference)
            ->where('month', $month)
            ->where('year', $year)
            ->avg('av');

        $plant = PlantCost::firstOrNew(['month' => $month, 'year' => $year]);
        $plant->update_value($year, $month, round((float) $avg, 1), $field);
    }

    /**
     * FTR medio reparti su plant_costs.of_ftr.
     */
    private function propagateFtr(int $month, int $year): void
    {
        $avg = RpOeeDepartment::where('month', $month)->where('year', $year)->avg('ftr');

        $plant = PlantCost::firstOrNew(['month' => $month, 'year' => $year]);
        $plant->update_value($year, $month, round((float) $avg, 1), 'of_ftr');
    }

    /**
     * Estrae [year, month] da ?periodo=YYYY-MM (o YYYY-MM-DD).
     */
    private function periodo(Request $request): array
    {
        $periodo = $request->get('periodo', now()->format('Y-m'));
        $parts = explode('-', $periodo);

        return [(int) $parts[0], (int) ($parts[1] ?? now()->format('m'))];
    }
}
