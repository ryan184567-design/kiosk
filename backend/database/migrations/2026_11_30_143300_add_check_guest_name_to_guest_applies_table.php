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
            $table->tinyInteger('check_guest_name')->default(0)->after('reservation_status')->comment('確認證件是否為來訪者: 0=未確認,1=符合,2=不符合');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('guest_applies', function (Blueprint $table) {
            $table->tinyInteger('check_guest_name');
        });
    }
};
