<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class AiBusinessRule extends Model
{
    use HasFactory;

    protected $table = 'ai_business_rules';

    protected $fillable = [
        'nome',
        'parole_chiave',
        'regola',
        'attiva',
        'ordine',
    ];

    protected $casts = [
        'attiva' => 'boolean',
    ];

    private const CACHE_KEY = 'ai_business_rules.prompt';

    protected static function booted()
    {
        $forget = fn() => Cache::forget(self::CACHE_KEY);

        static::saved($forget);
        static::deleted($forget);
    }

    /**
     * Blocco di testo con le regole attive, da iniettare nel system prompt dell'agente.
     * Cached 1h, invalidato automaticamente su salvataggio/eliminazione.
     */
    public static function promptBlock(): string
    {
        return Cache::remember(self::CACHE_KEY, 3600, function () {
            return static::where('attiva', true)
                ->orderBy('ordine')
                ->orderBy('id')
                ->get()
                ->map(function ($rule) {
                    $keywords = trim((string) $rule->parole_chiave);

                    return "- {$rule->nome}"
                        . ($keywords !== '' ? " (termini: {$keywords})" : '')
                        . ": {$rule->regola}";
                })
                ->implode("\n");
        });
    }
}
