<?php

namespace App\Console\Commands;

use App\Models\PlantCost;
use App\Models\RpOeeAvailability;
use App\Models\RpOeeDepartment;
use App\Models\RpOeeKm;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MigrateOldReportData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'report:migrate-old
                            {--only= : migra solo una parte (plant_costs|availability|departments|kms)}
                            {--fresh : svuota le tabelle di destinazione prima della copia}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Migra lo storico OEE e plant_costs dal vecchio DB (mysql_old) alle tabelle locali rp_oee_* e plant_costs';

    /**
     * Esegui la migrazione.
     */
    public function handle(): int
    {
        $only = $this->option('only');
        $fresh = $this->option('fresh');

        if ($fresh) {
            $this->warn('Opzione --fresh: svuoto le tabelle di destinazione.');
            RpOeeAvailability::truncate();
            RpOeeDepartment::truncate();
            RpOeeKm::truncate();
            PlantCost::truncate();
        }

        if (!$only || $only === 'availability')
            $this->migrateAvailability();

        if (!$only || $only === 'departments')
            $this->migrateDepartments();

        if (!$only || $only === 'kms')
            $this->migrateKms();

        if (!$only || $only === 'plant_costs')
            $this->migratePlantCosts();

        $this->info('Migrazione completata.');

        return Command::SUCCESS;
    }

    /**
     * report_strandings / report_bufferings / report_jacketings / report_colorings
     * -> rp_oee_availability (machinery/team risolti in nomi)
     */
    private function migrateAvailability(): void
    {
        $sources = [
            'report_strandings' => 'stranding',
            'report_bufferings' => 'buffering',
            'report_jacketings' => 'jacketing',
            'report_colorings' => 'coloring',
        ];

        // mappe id -> nome per macchine e team
        $machines = DB::connection('mysql_old')->table('report_machineries')
            ->pluck('machinery', 'id')->toArray();
        $teams = DB::connection('mysql_old')->table('report_teams')
            ->pluck('team', 'id')->toArray();

        $totale = 0;

        foreach ($sources as $table => $reference) {
            $count = 0;

            DB::connection('mysql_old')->table($table)
                ->orderBy('id')
                ->chunk(500, function ($rows) use ($reference, $machines, $teams, &$count) {
                    foreach ($rows as $row) {
                        RpOeeAvailability::updateOrCreate(
                            [
                                'reference' => $reference,
                                'machinery' => $machines[$row->machinery] ?? $row->machinery,
                                'team' => $this->normTeam($teams[$row->team] ?? $row->team),
                                'month' => $row->month,
                                'year' => $row->year,
                            ],
                            [
                                'week_1' => $row->week_1,
                                'week_2' => $row->week_2,
                                'week_3' => $row->week_3,
                                'week_4' => $row->week_4,
                                'week_5' => $row->week_5,
                                'av' => $row->av,
                            ]
                        );
                        $count++;
                    }
                });

            $this->info("{$table} ({$reference}): {$count} righe migrate.");
            $totale += $count;
        }

        $this->info("Availability totale: {$totale} righe.");
    }

    /**
     * report_run_times (righe reparto) + report_ftrs -> rp_oee_departments
     */
    private function migrateDepartments(): void
    {
        $count = 0;

        // performance_rate: righe aggregate per reparto (machinery NULL)
        DB::connection('mysql_old')->table('report_run_times')
            ->whereNull('machinery')
            ->orderBy('id')
            ->chunk(500, function ($rows) use (&$count) {
                foreach ($rows as $row) {
                    $reference = $row->report_reference ?? $row->reference_graphic ?? null;
                    if (empty($reference))
                        continue;

                    RpOeeDepartment::updateOrCreate(
                        ['reference' => $reference, 'month' => $row->month, 'year' => $row->year],
                        ['performance_rate' => $row->value]
                    );
                    $count++;
                }
            });

        $this->info("Performance rate (report_run_times): {$count} righe.");

        $count = 0;

        DB::connection('mysql_old')->table('report_ftrs')
            ->orderBy('id')
            ->chunk(500, function ($rows) use (&$count) {
                foreach ($rows as $row) {
                    RpOeeDepartment::updateOrCreate(
                        ['reference' => $row->reference, 'month' => $row->month, 'year' => $row->year],
                        ['ftr' => $row->value ?? $row->av]
                    );
                    $count++;
                }
            });

        $this->info("FTR (report_ftrs): {$count} righe.");
    }

    /**
     * Normalizza i nomi team del vecchio DB ('Team C' -> 'C')
     */
    private function normTeam(?string $name): ?string
    {
        if ($name === null)
            return null;

        $name = trim((string) preg_replace('/^team\s*/i', '', (string) $name));

        return $name === '' ? null : $name;
    }

    /**
     * report_kfkms / report_ckms -> rp_oee_kms (valori impianto, nessun reparto)
     */
    private function migrateKms(): void
    {
        $sources = [
            'report_kfkms' => 'kfkm',
            'report_ckms' => 'ckm',
        ];

        foreach ($sources as $table => $metric) {
            $count = 0;

            DB::connection('mysql_old')->table($table)
                ->orderBy('id')
                ->chunk(200, function ($rows) use ($metric, &$count) {
                    foreach ($rows as $row) {
                        if (empty($row->month) || empty($row->year))
                            continue;

                        RpOeeKm::updateOrCreate(
                            ['metric' => $metric, 'month' => (int) $row->month, 'year' => (int) $row->year],
                            [
                                'target' => $row->targhet,
                                'week_1' => $row->week_1,
                                'week_2' => $row->week_2,
                                'week_3' => $row->week_3,
                                'week_4' => $row->week_4,
                                'week_5' => $row->week_5,
                            ]
                        );
                        $count++;
                    }
                });

            $this->info("{$table} ({$metric}): {$count} righe migrate.");
        }
    }

    /**
     * plant_costs -> plant_costs (copia integrale storico)
     */
    private function migratePlantCosts(): void
    {
        $count = 0;

        DB::connection('mysql_old')->table('plant_costs')
            ->orderBy('id')
            ->chunk(200, function ($rows) use (&$count) {
                foreach ($rows as $row) {
                    $attributes = collect($row)->except(['id', 'created_at', 'updated_at'])->toArray();

                    PlantCost::updateOrCreate(
                        ['month' => $row->month, 'year' => $row->year],
                        $attributes
                    );
                    $count++;
                }
            });

        $this->info("plant_costs: {$count} righe migrate.");
    }
}
