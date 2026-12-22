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
        Schema::table('access_floor', function (Blueprint $table) {
            $table->text('ele_group_list')->after('floor_list')->comment('電梯群組列表');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('access_floor', function (Blueprint $table) {
            $table->dropColumn('ele_group_list');
        });
    }
};
