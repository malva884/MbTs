<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RpOeeDepartment extends Model
{
    use HasFactory;

    protected $table = 'rp_oee_departments';

    protected $fillable = [
        'reference', 'performance_rate', 'ftr', 'month', 'year',
    ];
}
