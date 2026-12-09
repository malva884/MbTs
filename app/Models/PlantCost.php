<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PlantCost extends Model
{
    use HasFactory;

    protected $fillable = [
        'id', 'of_ckm_production', 'cc_ckm_production', 'of_kfkm_production', 'cc_kg',
        'of_manpower_cost_op', 'cc_manpower_cost_op', 'of_manpower_cost_sup', 'cc_manpower_cost_sup',
        'of_eletric_power', 'cc_eletric_power', 'of_machine_spares', 'cc_machine_spares',
        'of_utility_cost', 'cc_utility_cost', 'of_employe_ofc', 'cc_employe_cc',
        'of_eff_sheathing', 'cc_eff_sheathing', 'of_eff_stranding', 'cc_eff_stranding',
        'of_eff_buffering', 'of_ftr', 'cc_ftr', 'of_scrap', 'cc_scrap',
        'of_excess_material', 'cc_excess_material', 'of_total', 'cc_total',
        'of_ckm_cost', 'cc_ckm_cost', 'of_cmk_employee', 'cc_cmk_employee',
        'kwh', 'smc', 'primary_well', 'secondary_well', 'recirculation',
        'month', 'year', 'data_creazione', 'manodopera', 'packaging', 'shipping',
        'of_manpower_cost_temp', 'cc_manpower_cost_temp', 'manpower_cost_sup_temp',
    ];

    /**
     * Aggiorna un campo del record mese/anno propagando il calcolo del costo ckm.
     * Stessa logica del vecchio Plant_cost::update_value del progetto OLF.
     */
    public function update_value($year, $month, $values, $camp)
    {
        if (!empty($this->id)) {
            $this->$camp = $values;
        } else {
            $this->month = $month;
            $this->year = $year;
            $this->$camp = $values;
        }

        if ($camp === 'of_ckm_production') {
            $this->of_total = ($this->of_manpower_cost_op ?? 0)
                + ($this->of_manpower_cost_sup ?? 0)
                + ($this->of_eletric_power ?? 0)
                + ($this->of_machine_spares ?? 0)
                + ($this->of_utility_cost ?? 0);

            if ($this->of_total > 0.00 && $this->of_ckm_production > 0.00)
                $this->of_ckm_cost = round($this->of_total / $this->of_ckm_production, 2);
        }

        $this->save();
    }
}
