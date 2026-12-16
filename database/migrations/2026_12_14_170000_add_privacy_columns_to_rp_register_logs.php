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
        Schema::table('rp_register_logs', function (Blueprint $table) {
            // blind index HMAC-SHA256 per ritrovare l'anagrafica oscurata al ritorno del visitatore
            $table->char('email_hash', 64)->nullable()->index()->after('email');
            // email cifrata (Crypt::encryptString) conservata dopo l'oscuramento GDPR
            $table->text('email_enc')->nullable()->after('email_hash');
            $table->timestamp('anonimizzato_at')->nullable()->index()->after('notifica_inviata');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('rp_register_logs', function (Blueprint $table) {
            $table->dropIndex(['email_hash']);
            $table->dropIndex(['anonimizzato_at']);
            $table->dropColumn(['email_hash', 'email_enc', 'anonimizzato_at']);
        });
    }
};
