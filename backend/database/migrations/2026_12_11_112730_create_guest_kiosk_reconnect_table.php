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
        Schema::create('guest_kiosk_reconnect', function (Blueprint $table) {
            $table->id();
            $table->string('reservation_id')->comment('預約單號');
            $table->unsignedInteger('event_type')->comment('事件類型: 0=新增預約,1=進場,2=離場');
            $table->dateTime('event_time')->comment('事件時間');
            $table->json('json_file')->comment('資料內容');
            $table->string('kiosk_id')->comment('訪客機ID');
            $table->tinyInteger('status')->default(0)->comment('更新狀態 0=未更新,1=已更新,2=更新失敗');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('guest_kiosk_reconnect');
    }
};
