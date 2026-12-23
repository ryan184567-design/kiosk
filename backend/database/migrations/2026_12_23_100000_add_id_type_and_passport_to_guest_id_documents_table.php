<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_id_documents', function (Blueprint $table) {
            $table->string('guest_id_type', 20)->default('twid')->after('guest_applies_id')->comment('證件類型：twid=身分證, passport=護照, insurance=健保卡');
            $table->string('passport_number_masked', 30)->nullable()->after('guest_id_number_enc')->comment('護照號碼脫敏值');
            $table->text('passport_number_enc')->nullable()->after('passport_number_masked')->comment('護照號碼 AES-256-GCM 密文');
            // 護照類型沒有身分證號，改為可為空
            $table->string('guest_id_number_masked', 20)->nullable()->change();
            $table->text('guest_id_number_enc')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('guest_id_documents', function (Blueprint $table) {
            $table->dropColumn(['guest_id_type', 'passport_number_masked', 'passport_number_enc']);
        });
    }
};
