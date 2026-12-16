<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {

		
		// Creazione Commesse/Revisioni
		$schedule->command('app:commesse')->hourlyAt(5);

		// Documenti Commesse
		$schedule->command('app:orderDocument')
            ->timezone('Europe/Amsterdam')
            ->hourlyAt(15);
			
		// Inventory Adjustment
        $schedule->command('app:inventory_adjustment')
            ->timezone('Europe/Amsterdam')
            ->weeklyOn(1, '12:00');

        // Scansiona la cartella Drive DDC
        $schedule->command('app:process-quality-ddc-pdf')
            ->timezone('Europe/Amsterdam')
            ->everyThreeMinutes();

        // Scansiona la cartella Drive di transito DDT
        $schedule->command('app:process-quality-pdf')
            ->timezone('Europe/Amsterdam')
            ->everyFiveMinutes();

        // Scansiona la cartella Drive DDT spedizioni ed estrae i dati di trasporto
        $schedule->command('app:extract-ddt-spedizioni')
            ->timezone('Europe/Amsterdam')
            ->everyFifteenMinutes();

        // Geocodifica/backfill destinazioni DDT (max 60/run: Nominatim rate limit 1 req/s)
        $schedule->command('app:geocode-ddt-spedizioni --limit=60')
            ->timezone('Europe/Amsterdam')
            ->hourly()
            ->withoutOverlapping();

        // Sincronizza cartelle Drive NC e carica allegati pendenti
        $schedule->command('nc:sync-drive')
            ->timezone('Europe/Amsterdam')
            ->everyThirtyMinutes();

        // Report settimanale movimenti magazzino tipo 309
        $schedule->command('app:pr_movements_weekly_report')
            ->timezone('Europe/Amsterdam')
            ->weeklyOn(1, '18:00');

        // Report presenze mensili (1° del mese, dati mese precedente)
        $schedule->command('app:hr_presenze_mensili')
            ->timezone('Europe/Amsterdam')
            ->monthlyOn(1, '08:30');

        // Report mensile costi spedizioni DDT (1° del mese, dati mese precedente)
        $schedule->command('app:report-ddt-spedizioni-mensile')
            ->timezone('Europe/Amsterdam')
            ->monthlyOn(1, '08:00');

        // Report giornaliero rate limit/utilizzo chiavi Gemini API via email
        $schedule->command('app:gemini-quota-report --email')->dailyAt('23:00');

        // Assenza Dipendenti Nuovo Sistema
        $schedule->command('app:dipendenti_assenti_new_system')
            ->timezone('Europe/Amsterdam')
            ->dailyAt('04:00');

        // Sincronizzazione Materiali da GP
        $schedule->command('app:sync_matariali')
            ->timezone('Europe/Amsterdam')
            ->everyTwoHours($minutes = 0);

        // Richiesta Ferie
        $schedule->command('app:hr-richiesta-giorni')
            ->timezone('Europe/Amsterdam')
            ->everyFiveMinutes();

        // Approvazioni Richiesta Ferie
        $schedule->command('app:hr-approvazioni-richieste')
            ->timezone('Europe/Amsterdam')
            ->everyThreeMinutes();

        // Notifiche nuovi ducumenti procedure
        $schedule->command('app:wf_procedure_to_be_approved')
            ->timezone('Europe/Amsterdam')
            ->dailyAt('18:00');

        // Sollecito Richieste Dipendenti
        $schedule->command('app:hr-sollecito-richiesta-giorni')
            ->timezone('Europe/Amsterdam')
            ->dailyAt('00:30');

        // Riallinea approvatori su cambio centro di costo
        $schedule->command('app:hr-riallinea-approvatori')
            ->timezone('Europe/Amsterdam')
            ->everyFiveMinutes()
            ->withoutOverlapping();

        // invio report ftr giornalienro
        $schedule->command('app:ftr_optical_daily')
            ->timezone('Europe/Amsterdam')
            ->dailyAt('22:00');

        // Controllo fabbisogni Ordine
        $schedule->command('app:check-fabbisogni-ordini-daily')
            ->timezone('Europe/Amsterdam')
            ->dailyAt('00:15');

        // creazione log giornalienro dei diametri su google driver
        $schedule->command('app:log-diametri-daily')
            ->timezone('Europe/Amsterdam')
            ->daily();

        // invio report checker settimanale
        $schedule->command('app:checker_reprot_weekly')
            ->timezone('Europe/Amsterdam')
            ->weekly();

        // invio reminder fai giornalienro
        $schedule->command('app:fai_reminder_daily')
            ->timezone('Europe/Amsterdam')
            ->dailyAt('07:00');

        // controllo strisciate gp
        $schedule->command('app:check_strisciate_gp')
            ->timezone('Europe/Amsterdam')
            ->hourly();

        // Oscuramento dati visitatori reception dopo 6 mesi dall'ultima visita (GDPR)
        $schedule->command('app:rp-register-anonymize')
            ->timezone('Europe/Amsterdam')
            ->dailyAt('02:00');


        // Preposti Check List
        $schedule->command('app:check-list')
            ->timezone('Europe/Amsterdam')
            ->monthly('06:00');


        // Check Quantità Giacenza Materiali Magazzino
/*

        $schedule->command('app:pr_check_quantity_stock')
            ->timezone('Europe/Amsterdam')
            ->dailyAt('10:17');




		// Notifica scadenza valutazioni competenze (ottobre, novembre, dicembre)
        $schedule->command('app:hr-competency-scadenza')
            ->timezone('Europe/Amsterdam')
            ->monthlyOn(1, '08:00');

		// Monitoraggio dispositivi di rete
        $schedule->command('network:monitor')
            ->timezone('Europe/Amsterdam')
            ->everyFiveMinutes();

        // $schedule->command('inspire')->hourly();

		// monitoraggio Client
		//$schedule->command('app:monitoring_client')
        //    ->timezone('Europe/Amsterdam')
        //    ->everyTwoMinutes();

		// monitoraggio asset
		//$schedule->command('app:monitoring_asset')
        //    ->timezone('Europe/Amsterdam')
        //    ->everyMinute();


		// Prenotazioni Mensa
        $schedule->command('app:mensa_week')
            ->timezone('Europe/Amsterdam')
            ->dailyAt('10:30');

        // Richiesta Ferie
        $schedule->command('app:hr-richiesta-giorni')
            ->timezone('Europe/Amsterdam')
            ->everyFiveMinutes();


        // Approvazioni Richiesta Ferie
        $schedule->command('app:hr-approvazioni-richieste')
            ->timezone('Europe/Amsterdam')
            ->everyThreeMinutes();


        // Assenza Dipendenti
        $schedule->command('app:dipendenti_assenti')
            ->timezone('Europe/Amsterdam')
            ->dailyAt('04:00');

        // Assenza Dipendenti Nuovo Sistema
        $schedule->command('app:dipendenti_assenti_new_system')
            ->timezone('Europe/Amsterdam')
            ->dailyAt('04:00');


        // Sincronizzazione Materiali da GP
        $schedule->command('app:sync_matariali')
            ->timezone('Europe/Amsterdam')
            ->everyTwoHours($minutes = 0);

        // Check task Scaduti
        $schedule->command('app:scadenza_task')
            ->timezone('Europe/Amsterdam')
            ->dailyAt('09:30');

*/

		
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
