<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('erp_price_sync_control', function (Blueprint $table) {
            $table->string('source_system', 32)->primary();
            $table->uuid('request_id')->nullable();
            $table->timestampTz('requested_at')->nullable();
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
        });
        DB::table('erp_price_sync_control')->insert(['source_system' => 'BPLUS']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('erp_price_sync_control');
    }
};
