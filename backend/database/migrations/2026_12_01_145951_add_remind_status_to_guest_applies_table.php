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
            $table->tinyInteger('remind_status')->default(0)->after('remind_time')->comment('是否已經提醒');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('guest_applies', function (Blueprint $table) {
            $table->dropColumn('remind_status');
        });
    }
};
