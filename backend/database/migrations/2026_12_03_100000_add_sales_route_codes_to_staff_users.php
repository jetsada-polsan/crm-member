<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bplus sales routes (ARFILE route code, e.g. 02 สายตระการ) an admin confirmed for a staff user.
 * Comma-separated like reservation_doc_types; used only for field-work scope.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_users', function (Blueprint $table) {
            $table->string('sales_route_codes', 255)->nullable()->after('reservation_doc_types');
        });
    }

    public function down(): void
    {
        Schema::table('staff_users', function (Blueprint $table) {
            $table->dropColumn('sales_route_codes');
        });
    }
};
