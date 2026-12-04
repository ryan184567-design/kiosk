<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 訪客機廣告：圖片／影片素材與播放設定（播放順序、有效期間、每日時段、星期、指定訪客機）。
     */
    public function up(): void
    {
        Schema::create('advertisements', function (Blueprint $table) {
            $table->id();
            $table->string('title', 100)->comment('廣告名稱');
            $table->string('media_type', 10)->comment('素材類型（image／video）');
            $table->string('file_path', 255)->comment('素材在私有磁碟的相對路徑');
            $table->string('original_name', 255)->comment('上傳時的原始檔名');
            $table->string('mime_type', 100)->comment('素材 MIME（由伺服器偵測）');
            $table->unsignedBigInteger('file_size')->comment('素材大小（bytes）');
            $table->char('sha256', 64)->comment('素材 SHA-256，訪客機下載後用來驗證與判斷是否需要重抓');
            $table->unsignedInteger('duration')->nullable()->comment('播放秒數：圖片為顯示秒數；影片省略代表播放完整長度');
            $table->unsignedInteger('sort')->default(0)->comment('播放順序（小的先播）');
            $table->boolean('is_enabled')->default(true)->comment('是否啟用');
            $table->dateTime('start_at')->nullable()->comment('有效期間起，null 為不限');
            $table->dateTime('end_at')->nullable()->comment('有效期間迄，null 為不限');
            $table->string('daily_start', 5)->nullable()->comment('每日播放時段起 HH:mm，null 為全天');
            $table->string('daily_end', 5)->nullable()->comment('每日播放時段迄 HH:mm（小於起時為跨午夜）');
            $table->json('weekdays')->nullable()->comment('播放星期（1=週一…7=週日），null 為每天');
            $table->json('kiosk_ids')->nullable()->comment('指定播放的訪客機編號，null 為全部訪客機');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_enabled', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advertisements');
    }
};
