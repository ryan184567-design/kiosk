<?php

use App\Api\Guest\Support\GuestIdCrypto;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 姓名不屬敏感資料（敏感的只有證件號碼與影像），改回明文儲存：新增 guest_name，
// 把既有的姓名密文解密回填，確認全數成功後才移除脫敏欄與密文欄。
// 可重複執行：欄位已存在／已移除時會略過對應步驟；任何一筆解密失敗就中止，不會刪除密文。
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('guest_id_documents', 'guest_name')) {
            Schema::table('guest_id_documents', function (Blueprint $table) {
                $table->string('guest_name', 100)->default('')->after('guest_id_type')->comment('證件人姓名（明文）');
            });
        }

        if (! Schema::hasColumn('guest_id_documents', 'guest_name_enc')) {
            return;
        }

        $rows = DB::table('guest_id_documents')->get(['id', 'guest_name_enc']);
        foreach ($rows as $row) {
            try {
                $name = GuestIdCrypto::decryptText((string) $row->guest_name_enc);
            } catch (\Throwable $e) {
                throw new RuntimeException("guest_id_documents.id={$row->id} 姓名密文解密失敗，已中止遷移（未刪除任何資料）。請確認 GUEST_ID_ENCRYPT_KEY／GUEST_ID_ENCRYPT_PREVIOUS_KEYS 後重跑。", 0, $e);
            }
            DB::table('guest_id_documents')->where('id', $row->id)->update(['guest_name' => mb_substr($name, 0, 100)]);
        }

        Schema::table('guest_id_documents', function (Blueprint $table) {
            $table->dropColumn(['guest_name_masked', 'guest_name_enc']);
        });
    }

    public function down(): void
    {
        // 還原為脫敏＋密文需要金鑰，且姓名已改明文，不提供反向遷移
    }
};
