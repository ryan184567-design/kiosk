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
        Schema::create('access_crards_sp', function (Blueprint $table) {
            $table->id();
            $table->string('access_card_id')->comment('卡號ID');
            $table->string('card_number')->comment('卡號');
            $table->string('person_id')->comment('門禁卡編號');
            $table->integer('floor')->comment('樓層');
            $table->date('reserve_date')->comment('使用日期');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('access_crards_sp');
    }
};
