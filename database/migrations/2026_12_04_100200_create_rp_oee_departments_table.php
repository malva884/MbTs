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
        Schema::create('rp_oee_departments', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20); // stranding | buffering | jacketing
            $table->float('performance_rate')->nullable();
            $table->float('ftr')->nullable();
            $table->integer('month');
            $table->integer('year');
            $table->timestamps();

            $table->unique(['reference', 'month', 'year']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rp_oee_departments');
    }
};
