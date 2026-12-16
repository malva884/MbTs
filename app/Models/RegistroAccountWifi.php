<?php

namespace App\Models;

use App\Jobs\CredenzialiWifi;
use App\Jobs\NotificaCreazioneWifi;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class RegistroAccountWifi extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'id','register_id','nome','email','username','password', 'azienda', 'data_inizio', 'data_fine','stato','rete','user'
    ];

    public $status =[
        0 =>'Da Creare',
        1 =>'Crato',
    ];

    public static function create($nome, $email, $username, $password, $azienda, $user , $register_id = null)
    {
        // se esiste già un account wifi creato oggi per questo visitatore non ne creo un altro
        $esistente = RegistroAccountWifi::where('register_id', $register_id)
            ->whereDate('created_at', today())
            ->orderBy('created_at', 'desc')
            ->first();

        if($esistente)
            return $esistente;

        // validità wifi: da adesso alla fine del giorno corrente
        $obj = new RegistroAccountWifi();
        $obj->nome = $nome;
        $obj->email = $email;
        $obj->user = $user;
        $obj->register_id = $register_id;
        $obj->username = $username;
        $obj->password = $password;
        $obj->azienda = $azienda;
        $obj->data_inizio = now();
        $obj->data_fine = now()->endOfDay();
        $obj->stato = false;
        $obj->save();

        Dispatch(new CredenzialiWifi($obj->id));

        $users = Utility::users_notify(['richiesta_wifi']);
        $accounts = [$obj];
        Mail::send('emails/email_richiesta_wifi', compact('accounts'), function ($message) use ($users) {
            $message
                ->to($users)
                ->subject('Richiesta Credenziala Wifi');
        });
        return $obj;
    }
}
