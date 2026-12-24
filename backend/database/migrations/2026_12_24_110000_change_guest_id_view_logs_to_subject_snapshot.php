<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 查看日誌的重點是「誰查看了誰的證件資料」（資料外洩時追查用），不是查了哪個欄位：
// 新增「被查看者」快照（證件資料 id、姓名、證件類型、脫敏證件號），用現有證件資料回填舊日誌後，移除 fields 欄位。
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('guest_id_view_logs', 'guest_name')) {
            Schema::table('guest_id_view_logs', function (Blueprint $table) {
                $table->unsignedBigInteger('guest_id_document_id')->nullable()->after('reservation_id')->comment('被查看的證件資料ID');
                $table->string('guest_name', 100)->nullable()->after('guest_id_document_id')->comment('被查看者姓名（當下快照）');
                $table->string('guest_id_type', 20)->nullable()->after('guest_name')->comment('證件類型（當下快照）');
                $table->string('guest_id_number_masked', 30)->nullable()->after('guest_id_type')->comment('被查看者脫敏證件號（當下快照）');
                $table->index('guest_name');
            });
        }

        // 舊日誌：用同預約單的證件資料回填被查看者快照
        $logs = DB::table('guest_id_view_logs')->whereNull('guest_name')->get(['id', 'guest_applies_id']);
        foreach ($logs as $log) {
            $doc = DB::table('guest_id_documents')->where('guest_applies_id', $log->guest_applies_id)->first();
            if (! $doc) {
                continue;
            }
            DB::table('guest_id_view_logs')->where('id', $log->id)->update([
                'guest_id_document_id' => $doc->id,
                'guest_name' => $doc->guest_name,
                'guest_id_type' => $doc->guest_id_type,
                'guest_id_number_masked' => $doc->guest_id_number_masked ?? $doc->passport_number_masked,
            ]);
        }

        if (Schema::hasColumn('guest_id_view_logs', 'fields')) {
            Schema::table('guest_id_view_logs', function (Blueprint $table) {
                $table->dropColumn('fields');
            });
        }
    }

    public function down(): void
    {
        // 日誌為稽核資料，不提供反向遷移
    }
};
