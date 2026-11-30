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
        Schema::table('line_chat_threads', function (Blueprint $table) {
            $table->string('requested_member_phone', 20)->nullable();
            $table->timestampTz('member_link_requested_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('line_chat_threads', function (Blueprint $table) {
            $table->dropColumn(['requested_member_phone', 'member_link_requested_at']);
        });
    }
};
