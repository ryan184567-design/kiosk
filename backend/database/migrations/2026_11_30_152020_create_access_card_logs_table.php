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
        Schema::create('access_card_logs', function (Blueprint $table) {
            $table->id();
            $table->string('card_number')->default(1)->comment('卡號');
            $table->Integer('guest_applies_id')->default(0)->comment('預約單ID');
            $table->string('remark', 200)->nullable()->comment('說明狀態');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('access_card_logs');
    }
};
