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
        Schema::table('guest_applies', function (Blueprint $table) {
            $table->unsignedInteger('complete_status')->default(0)->after('reservation_status')->comment('結案狀態 0=未結案,1=已結案');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('guest_applies', function (Blueprint $table) {
            $table->dropColumn('complete_status');
        });
    }
};
