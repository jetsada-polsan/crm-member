<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer tiers by 90-day spend, a monthly points cap per tier, and point expiry.
 * Adds tables and nullable columns only; existing ledger rows are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_tiers', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 32)->unique();
            $t->string('name', 80);
            $t->decimal('min_spend_3m', 14, 2);
            $t->unsignedInteger('monthly_point_cap')->nullable();
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
        });

        Schema::table('loyalty_rules', function (Blueprint $t): void {
            $t->unsignedInteger('monthly_point_cap')->nullable();
            $t->unsignedSmallInteger('points_expire_months')->nullable();
        });

        Schema::table('loyalty_rewards', function (Blueprint $t): void {
            $t->string('min_tier_code', 32)->nullable();
        });

        $now = now();
        DB::table('loyalty_tiers')->insert([
            ['code' => 'SILVER', 'name' => 'Silver', 'min_spend_3m' => 20000, 'monthly_point_cap' => 600, 'sort_order' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'GOLD', 'name' => 'Gold', 'min_spend_3m' => 60000, 'monthly_point_cap' => 1200, 'sort_order' => 2, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'PLATINUM', 'name' => 'Platinum', 'min_spend_3m' => 150000, 'monthly_point_cap' => 2500, 'sort_order' => 3, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::table('loyalty_rewards', fn (Blueprint $t) => $t->dropColumn('min_tier_code'));
        Schema::table('loyalty_rules', fn (Blueprint $t) => $t->dropColumn(['monthly_point_cap', 'points_expire_months']));
        Schema::dropIfExists('loyalty_tiers');
    }
};
