<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Valori impianto Kf Km / Ckm (target + settimane) per il report OEE.
     */
    public function up(): void
    {
        Schema::create('rp_oee_kms', function (Blueprint $table) {
            $table->id();
            $table->string('metric', 10); // kfkm | ckm
            $table->decimal('target', 12, 2)->nullable();
            $table->float('week_1')->nullable();
            $table->float('week_2')->nullable();
            $table->float('week_3')->nullable();
            $table->float('week_4')->nullable();
            $table->float('week_5')->nullable();
            $table->integer('month');
            $table->integer('year');
            $table->timestamps();

            $table->unique(['metric', 'month', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rp_oee_kms');
    }
};
