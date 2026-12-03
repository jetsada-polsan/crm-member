<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('staff_users', 'can_manage_product_images')) {
            Schema::table('staff_users', function (Blueprint $table): void {
                $table->boolean('can_manage_product_images')->default(false);
            });
        }

        if (! Schema::hasTable('erp_product_images')) {
            Schema::create('erp_product_images', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->foreignId('erp_product_id')->constrained('erp_products')->cascadeOnDelete();
                $table->string('image_url', 2048);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->foreignId('created_by_staff_id')->nullable()->constrained('staff_users')->nullOnDelete();
                $table->timestampsTz();
                $table->index(['erp_product_id', 'sort_order']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_product_images');

        if (Schema::hasColumn('staff_users', 'can_manage_product_images')) {
            Schema::table('staff_users', function (Blueprint $table): void {
                $table->dropColumn('can_manage_product_images');
            });
        }
    }
};
