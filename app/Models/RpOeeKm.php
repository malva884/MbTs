<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RpOeeKm extends Model
{
    protected $table = 'rp_oee_kms';

    protected $fillable = [
        'metric',
        'target',
        'week_1',
        'week_2',
        'week_3',
        'week_4',
        'week_5',
        'month',
        'year',
    ];
}
