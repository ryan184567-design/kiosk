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
        Schema::table('access_cards', function (Blueprint $table) {
            $table->integer('guest_applies_id')->default(0)->after('access_number')->comment('目前使用中的預約單ID');
            $table->string('reservation_id')->nullable()->after('guest_applies_id')->comment('目前使用中的預約單號');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('access_cards', function (Blueprint $table) {
            $table->dropColumn('guest_applies_id');
            $table->dropColumn('reservation_id');
        });
    }
};
