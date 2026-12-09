<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RpOeeAvailability extends Model
{
    use HasFactory;

    protected $table = 'rp_oee_availability';

    protected $fillable = [
        'reference', 'machinery', 'team',
        'week_1', 'week_2', 'week_3', 'week_4', 'week_5',
        'av', 'month', 'year',
    ];

    /**
     * Ricalcola la media delle settimane valorizzate.
     */
    public function recomputeAv(): void
    {
        $weeks = array_filter([
            $this->week_1, $this->week_2, $this->week_3, $this->week_4, $this->week_5,
        ], static fn ($v) => $v !== null && (float) $v != 0);

        $this->av = count($weeks) > 0
            ? round(array_sum($weeks) / count($weeks), 1)
            : null;
    }
}
