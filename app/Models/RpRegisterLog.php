<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class RpRegisterLog extends Model
{
    use HasFactory, HasUuids;

    // placeholder scritto sui campi oscurati per privacy (GDPR)
    public const ANON_PLACEHOLDER = '***';

    protected $fillable = [
        'id','evento_id','cod_riferimento','cod_tessera','user','data_prevista','data_scadenza',
        'attivo','email','email_hash','email_enc','nome','azienda','wifi','password_wifi',
        'username_wifi','notifica_inviata','informativa','anonimizzato_at'
    ];

    protected $casts = [
        'anonimizzato_at' => 'datetime',
    ];

    public static function normalizeEmail(?string $email): ?string
    {
        if ($email === null)
            return null;

        $normalized = strtolower(trim($email));

        return $normalized === '' ? null : $normalized;
    }

    // blind index HMAC-SHA256 con pepper dedicato (VISITOR_HASH_PEPPER), non la APP_KEY
    public static function emailHash(string $email): string
    {
        return hash_hmac('sha256', $email, (string) config('app.visitor_hash_pepper'));
    }

    // genera credenziali wifi univoche (solo lettere e numeri) se non già presenti
    public function generaCredenzialiWifi(): void
    {
        if(empty($this->username_wifi)){
            do {
                $username = strtolower(Str::random(10));
            } while (
                RpRegisterLog::where('username_wifi', $username)->exists()
                || RegistroAccountWifi::where('username', $username)->exists()
            );

            $this->username_wifi = $username;
        }

        if(empty($this->password_wifi))
            $this->password_wifi = Str::password(8, true, true, false, false);
    }

    // ad ogni assegnazione di un'email valida mantiene allineato il blind index
    public function setEmailAttribute($value): void
    {
        $this->attributes['email'] = $value;

        $normalized = static::normalizeEmail($value);
        if ($normalized !== null && $normalized !== self::ANON_PLACEHOLDER)
            $this->attributes['email_hash'] = static::emailHash($normalized);
    }

    public static function create($request)
    {
        $obj = new RpRegisterLog();
        $obj->cod_riferimento = Str::uuid();
        $obj->data_prevista = $request->get('data_prevista').' 07:00:00';
        $obj->data_scadenza = $request->get('data_scadenza').' 23:59:59';
        $obj->wifi = ($request['wifi'] == 'true' ? true:false );
        $obj->informativa = ($request['informativa'] == 'true' ? true:false );
        if($obj->wifi)
            $obj->generaCredenzialiWifi();

        $obj->save();

    }

    public static function inviaNotifica($id)
    {
        $users = DB::table('rp_register_notifications')->select('rp_register_logs.nome','rp_register_logs.azienda','users.email')
            ->join('users','users.id','rp_register_notifications.user')
            ->join('rp_register_logs','rp_register_logs.id','rp_register_notifications.register_id')
            ->where('register_id',$id)
            ->where('rp_register_notifications.attivo',true)
            ->groupBy('rp_register_logs.nome','rp_register_logs.azienda','users.email')
            ->get();
        foreach ($users as $user){
            $info = [
                'nome' => $user->nome,
                'azienda' => $user->azienda,
                'email' => $user->email,
            ];
            Mail::send('emails/email_visitatore_arrivato', compact('info'), function ($message) use($info) {
                $message
                    ->to($info['email'])
                    ->subject('Notifica Visitatore.');
            });
        }

    }
}
