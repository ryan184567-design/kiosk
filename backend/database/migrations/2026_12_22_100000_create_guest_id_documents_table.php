<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 訪客身分證資料：與預約單一對一。姓名、號碼各存「脫敏值」（列表顯示用）與「AES 密文」（授權後才解密）。
        Schema::create('guest_id_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('guest_applies_id')->unique()->comment('預約單ID');
            $table->string('guest_name_masked', 100)->comment('姓名脫敏值，例 王○民');
            $table->text('guest_name_enc')->comment('姓名 AES-256-GCM 密文');
            $table->string('guest_id_number_masked', 20)->comment('身分證號脫敏值，例 F1******19');
            $table->text('guest_id_number_enc')->comment('身分證號 AES-256-GCM 密文');
            $table->string('image_path', 255)->nullable()->comment('加密影像檔相對路徑（local 磁碟）');
            $table->string('image_mime', 50)->nullable()->comment('影像原始 MIME');
            $table->unsignedInteger('image_size')->nullable()->comment('影像原始大小（位元組）');
            $table->string('kiosk_id', 32)->nullable()->comment('採集的訪客機編號');
            $table->timestamps();
        });

        // 查看日誌：只增不改。誰、何時、從哪裡、看了哪一筆的哪些資料、結果如何。
        Schema::create('guest_id_view_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->comment('操作者ID');
            $table->string('user_name', 100)->nullable()->comment('操作者名稱（當下快照）');
            $table->unsignedBigInteger('guest_applies_id')->comment('被查看的預約單ID');
            $table->string('reservation_id', 50)->nullable()->comment('預約單號（當下快照）');
            $table->string('action', 30)->comment('view_info=查看姓名及身分證號, view_image=查看身分證影像');
            $table->json('fields')->nullable()->comment('查看的欄位清單');
            $table->string('result', 20)->comment('success／not_found／error');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['guest_applies_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_id_view_logs');
        Schema::dropIfExists('guest_id_documents');
    }
};
