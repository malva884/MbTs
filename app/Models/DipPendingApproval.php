<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Modello lato MbTs per la tabella pending_approvals della Bacheca Dipendenti.
 * Usato per pubblicare le richieste da approvare e leggere gli esiti remoti.
 */
class DipPendingApproval extends Model
{
    use HasFactory;

    const ESITO_APPROVATA = 1;
    const ESITO_RIFIUTATA = 2;

    protected $connection = 'mysql_dipendenti';

    protected $table = 'pending_approvals';

    protected $guarded = [];

    protected $casts = [
        'dati' => 'array',
        'esito' => 'integer',
        'inviata' => 'boolean',
        'approvato_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function isPending(): bool
    {
        return $this->esito === null;
    }

    /**
     * Esiti decisi sulla Bacheca e non ancora consumati da MbTs.
     */
    public function scopeToConsume($query)
    {
        return $query->whereNotNull('esito')->where('inviata', false);
    }
}
