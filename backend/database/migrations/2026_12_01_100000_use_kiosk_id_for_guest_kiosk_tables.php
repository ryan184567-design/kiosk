<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 訪客機改用「訪客機編號」（標頭 X-Kiosk-Id，例 KIOSK-01）區分，不再用 App ID：
     * 所有訪客機共用同一個 App，App ID 分不出是哪一台。
     * - guest_kiosk_statuses：app_id 改成 kiosk_id。舊資料是以 App ID 為鍵的暫態（最後回報時間＋目前故障），
     *   對不到訪客機編號，直接清空；訪客機下一次心跳（30 秒內）就會重建。
     * - guest_kiosk_logs：新增 kiosk_id；app_id 保留，記錄是哪個 App 呼叫的。
     */
    public function up(): void
    {
        DB::table('guest_kiosk_statuses')->delete();

        Schema::table('guest_kiosk_statuses', function (Blueprint $table) {
            $table->dropUnique(['app_id']);
        });
        Schema::table('guest_kiosk_statuses', function (Blueprint $table) {
            $table->renameColumn('app_id', 'kiosk_id');
        });
        Schema::table('guest_kiosk_statuses', function (Blueprint $table) {
            $table->string('kiosk_id', 32)->comment('訪客機編號（標頭 X-Kiosk-Id，例 KIOSK-01）')->change();
            $table->unique('kiosk_id');
        });

        Schema::table('guest_kiosk_logs', function (Blueprint $table) {
            $table->string('kiosk_id', 32)->nullable()->after('id')->comment('訪客機編號（標頭 X-Kiosk-Id，例 KIOSK-01）');
            $table->index(['kiosk_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('guest_kiosk_logs', function (Blueprint $table) {
            $table->dropIndex(['kiosk_id', 'created_at']);
            $table->dropColumn('kiosk_id');
        });

        DB::table('guest_kiosk_statuses')->delete();

        Schema::table('guest_kiosk_statuses', function (Blueprint $table) {
            $table->dropUnique(['kiosk_id']);
        });
        Schema::table('guest_kiosk_statuses', function (Blueprint $table) {
            $table->renameColumn('kiosk_id', 'app_id');
        });
        Schema::table('guest_kiosk_statuses', function (Blueprint $table) {
            $table->string('app_id', 64)->comment('訪客機的 App ID（factory_apps.app_id）')->change();
            $table->unique('app_id');
        });
    }
};
