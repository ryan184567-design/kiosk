<?php

/* *****************************************
File: GuestNamePlainMigrationTest.php
Author: cliffdean
Date: 2026-12-24
Description: 姓名改明文儲存的遷移測試：舊結構的姓名密文要正確回填，解密失敗時不可刪除密文
***************************************** */

namespace Tests\Feature\Factory;

use App\Api\Guest\Support\GuestIdCrypto;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class GuestNamePlainMigrationTest extends FactoryTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_24_100000_store_guest_name_plain_in_guest_id_documents_table.php';

    protected function setUp(): void
    {
        parent::setUp();

        config(['guest.id_encrypt_key' => 'base64:'.base64_encode(random_bytes(32))]);

        // 只建到「姓名還是脫敏＋密文」的舊結構
        Artisan::call('migrate', [
            '--database' => 'sqlite', '--force' => true, '--realpath' => true,
            '--path' => array_map('base_path', [
                'database/migrations/2026_12_22_100000_create_guest_id_documents_table.php',
                'database/migrations/2026_12_23_100000_add_id_type_and_passport_to_guest_id_documents_table.php',
            ]),
        ]);
    }

    private function insertOld(int $applyId, string $nameEnc): void
    {
        DB::table('guest_id_documents')->insert([
            'guest_applies_id' => $applyId, 'guest_id_type' => 'twid',
            'guest_name_masked' => '王○明', 'guest_name_enc' => $nameEnc,
            'guest_id_number_masked' => 'F1******19', 'guest_id_number_enc' => GuestIdCrypto::encryptText('F128264419'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function runMigration(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    public function test_既有姓名密文會解密回填並移除舊欄位(): void
    {
        $this->insertOld(1, GuestIdCrypto::encryptText('王小明'));
        $this->insertOld(2, GuestIdCrypto::encryptText('歐陽小文'));

        $this->runMigration();

        $this->assertSame(['王小明', '歐陽小文'], DB::table('guest_id_documents')->orderBy('guest_applies_id')->pluck('guest_name')->all());
        $this->assertFalse(Schema::hasColumn('guest_id_documents', 'guest_name_masked'));
        $this->assertFalse(Schema::hasColumn('guest_id_documents', 'guest_name_enc'));
        // 證件號碼不受影響
        $this->assertSame('F1******19', DB::table('guest_id_documents')->value('guest_id_number_masked'));

        // 可重複執行
        $this->runMigration();
        $this->assertSame(2, DB::table('guest_id_documents')->count());
    }

    public function test_有一筆解密失敗就中止且不刪除任何密文(): void
    {
        $this->insertOld(1, GuestIdCrypto::encryptText('王小明'));
        $this->insertOld(2, base64_encode(random_bytes(60))); // 壞掉的密文

        try {
            $this->runMigration();
            $this->fail('應該中止遷移');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('id=2', $e->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('guest_id_documents', 'guest_name_enc'));
        $this->assertTrue(Schema::hasColumn('guest_id_documents', 'guest_name_masked'));
        $this->assertSame(2, DB::table('guest_id_documents')->whereNotNull('guest_name_enc')->count());
    }

    public function test_舊查看日誌會用證件資料回填被查看者快照並移除fields(): void
    {
        $this->insertOld(1, GuestIdCrypto::encryptText('王小明'));
        $this->runMigration(); // 先把姓名改成明文

        DB::table('guest_id_view_logs')->insert([
            ['user_id' => 7, 'user_name' => '管理員', 'guest_applies_id' => 1, 'reservation_id' => 'GA1', 'action' => 'view_info', 'fields' => '["guest_name"]', 'result' => 'success', 'ip' => '10.0.0.1', 'created_at' => now()],
            ['user_id' => 7, 'user_name' => '管理員', 'guest_applies_id' => 99, 'reservation_id' => 'GA99', 'action' => 'view_info', 'fields' => '[]', 'result' => 'not_found', 'ip' => '10.0.0.1', 'created_at' => now()],
        ]);

        (require base_path('database/migrations/2026_12_24_110000_change_guest_id_view_logs_to_subject_snapshot.php'))->up();

        $logs = DB::table('guest_id_view_logs')->orderBy('id')->get();
        $this->assertSame(['王小明', 'twid', 'F1******19'], [$logs[0]->guest_name, $logs[0]->guest_id_type, $logs[0]->guest_id_number_masked]);
        $this->assertNotNull($logs[0]->guest_id_document_id);
        // 當時就查無資料的日誌，沒有可回填的對象
        $this->assertNull($logs[1]->guest_name);
        $this->assertFalse(Schema::hasColumn('guest_id_view_logs', 'fields'));
        $this->assertSame(2, $logs->count());
    }
}
