<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_quotations', function (Blueprint $t): void {
            $t->id();
            $t->string('quote_no', 32)->unique();
            $t->string('share_token', 64)->unique();
            $t->foreignId('staff_user_id')->constrained('staff_users')->restrictOnDelete();
            $t->foreignId('erp_customer_id')->nullable()->constrained('erp_customers')->nullOnDelete();
            $t->string('customer_name', 255);
            $t->string('customer_phone', 40)->nullable();
            $t->string('customer_address', 500)->nullable();
            $t->decimal('subtotal', 18, 2);
            $t->decimal('discount', 18, 2)->default(0);
            $t->decimal('total', 18, 2);
            $t->string('note', 1000)->nullable();
            $t->date('valid_until');
            $t->timestampTz('revoked_at')->nullable();
            $t->unsignedInteger('view_count')->default(0);
            $t->timestampTz('first_viewed_at')->nullable();
            $t->timestampTz('last_viewed_at')->nullable();
            $t->timestampsTz();
            $t->index(['staff_user_id', 'created_at']);
        });
        Schema::create('sales_quotation_items', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('quotation_id')->constrained('sales_quotations')->cascadeOnDelete();
            $t->unsignedSmallInteger('line_no');
            $t->string('erp_product_code', 64)->nullable();
            $t->string('product_name', 255);
            $t->string('unit', 60)->nullable();
            $t->decimal('qty', 18, 3);
            $t->decimal('unit_price', 18, 2);
            $t->decimal('line_discount', 18, 2)->default(0);
            $t->decimal('amount', 18, 2);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_quotation_items');
        Schema::dropIfExists('sales_quotations');
    }
};
