<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('erp_products', function (Blueprint $table): void {
            if (! Schema::hasColumn('erp_products', 'image_url')) {
                $table->string('image_url', 2048)->nullable()->after('unit');
            }
        });
    }

    public function down(): void
    {
        Schema::table('erp_products', function (Blueprint $table): void {
            if (Schema::hasColumn('erp_products', 'image_url')) {
                $table->dropColumn('image_url');
            }
        });
    }
};
