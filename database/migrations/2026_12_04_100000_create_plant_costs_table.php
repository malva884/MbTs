<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('plant_costs', function (Blueprint $table) {
            $table->id();
            $table->float('of_ckm_production')->nullable();
            $table->float('cc_ckm_production')->nullable();
            $table->float('of_kfkm_production')->nullable();
            $table->float('cc_kg')->nullable();
            $table->float('of_manpower_cost_op')->nullable();
            $table->float('cc_manpower_cost_op')->nullable();
            $table->float('of_manpower_cost_sup')->nullable();
            $table->float('cc_manpower_cost_sup')->nullable();
            $table->float('of_manpower_cost_temp')->nullable();
            $table->float('cc_manpower_cost_temp')->nullable();
            $table->float('manpower_cost_sup_temp')->nullable();
            $table->float('of_eletric_power')->nullable();
            $table->float('cc_eletric_power')->nullable();
            $table->float('of_machine_spares')->nullable();
            $table->float('cc_machine_spares')->nullable();
            $table->float('of_utility_cost')->nullable();
            $table->float('cc_utility_cost')->nullable();
            $table->float('of_employe_ofc')->nullable();
            $table->float('cc_employe_cc')->nullable();
            $table->float('of_eff_sheathing')->nullable();
            $table->float('cc_eff_sheathing')->nullable();
            $table->float('of_eff_stranding')->nullable();
            $table->float('cc_eff_stranding')->nullable();
            $table->float('of_eff_buffering')->nullable();
            $table->float('of_ftr')->nullable();
            $table->float('cc_ftr')->nullable();
            $table->float('of_scrap')->nullable();
            $table->float('cc_scrap')->nullable();
            $table->float('of_excess_material')->nullable();
            $table->float('cc_excess_material')->nullable();
            $table->float('of_total')->nullable();
            $table->float('cc_total')->nullable();
            $table->float('of_ckm_cost')->nullable();
            $table->float('cc_ckm_cost')->nullable();
            $table->float('of_cmk_employee')->nullable();
            $table->float('cc_cmk_employee')->nullable();
            $table->float('kwh')->nullable();
            $table->float('smc')->nullable();
            $table->float('primary_well')->nullable();
            $table->float('secondary_well')->nullable();
            $table->float('recirculation')->nullable();
            $table->float('manodopera')->nullable();
            $table->float('packaging')->nullable();
            $table->float('shipping')->nullable();
            $table->integer('month')->nullable();
            $table->integer('year')->nullable();
            $table->date('data_creazione')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('plant_costs');
    }
};
