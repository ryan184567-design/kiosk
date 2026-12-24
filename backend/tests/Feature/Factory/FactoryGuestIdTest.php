<?php

/* *****************************************
File: FactoryGuestIdTest.php
Author: cliffdean
Date: 2026-12-22
Description: 訪客身分證留存測試：總開關、報到寫入（加密＋脫敏）、查看明文／影像、查看日誌、到期清除
***************************************** */

namespace Tests\Feature\Factory;

use App\Api\Access\Services\AccessService;
use App\Api\Guest\Models\GuestApply;
use App\Api\Guest\Models\GuestIdDocument;
use App\Api\Guest\Models\GuestIdViewLog;
use App\Api\Guest\Models\GuestSlot;
use App\Api\Guest\Services\GuestIdService;
use App\Api\User\Models\User;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FactoryGuestIdTest extends FactoryTestCase
{
    private string $storageRoot;

    protected function setUp(): void
    {
        parent::setUp();

        // 影像加密檔寫到暫存目錄，不污染 storage
        $this->storageRoot = sys_get_temp_dir().'/guest_id_test_'.bin2hex(random_bytes(4));
        config([
            'filesystems.disks.local.root' => $this->storageRoot,
            'guest.id_store_enabled' => true,
            'guest.id_encrypt_key' => 'base64:'.base64_encode(random_bytes(32)),
        ]);

        // 門禁系統（BuildingPlus）換成假物件：測試不碰外部系統
        $this->app->bind(AccessService::class, fn () => new class extends AccessService
        {
            public function AddAccess(int $card_number, int $door_floor, int $insert_card_id, string $PersonId, string $start_time, string $end_time) {}

            public function DeleteAccess(string $card_no) {}
        });
        Storage::forgetDisk('local');

        // 選卡查詢用到 MySQL 的 REGEXP；sqlite 沒有這個函式，連線建立時補註冊
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $e) {
            $pdo = $e->connection->getPdo();
            if ($pdo instanceof \Pdo\Sqlite) {
                $pdo->createFunction('regexp', fn ($p, $v) => preg_match('/'.str_replace('/', '\\/', $p).'/u', (string) $v) ? 1 : 0, 2);
            }
        });
        DB::purge('sqlite');
        DB::purge('site_current');

        Artisan::call('migrate', [
            '--database' => 'sqlite', '--force' => true, '--realpath' => true,
            '--path' => array_map('base_path', [
                'database/migrations/2026_11_19_093129_create_guest_slot_table.php',
                'database/migrations/2026_11_19_154742_add_guest_applies_id_to_guest_slots_table.php',
                'database/migrations/2026_11_26_152414_create_access_cards_table.php',
                'database/migrations/2026_11_27_110045_change_access_cards_card_number_to_string.php',
                'database/migrations/2026_11_30_150748_add_guest_applies_id_to_access_cards_table.php',
                'database/migrations/2026_11_30_152020_create_access_card_logs_table.php',
                'database/migrations/2026_11_27_150000_add_guest_company_portal_tables.php',
                'database/migrations/2026_11_30_143300_add_check_guest_name_to_guest_applies_table.php',
                'database/migrations/2024_01_02_000013_create_system_dictionaries_table.php',
                'database/migrations/2024_01_02_000014_create_system_dictionary_items_table.php',
                'database/migrations/2026_12_22_100000_create_guest_id_documents_table.php',
                'database/migrations/2026_12_23_100000_add_id_type_and_passport_to_guest_id_documents_table.php',
                'database/migrations/2026_12_24_100000_store_guest_name_plain_in_guest_id_documents_table.php',
                'database/migrations/2026_12_24_110000_change_guest_id_view_logs_to_subject_snapshot.php',
            ]),
        ]);
    }

    protected function tearDown(): void
    {
        $this->deleteDir($this->storageRoot);

        parent::tearDown();
    }

    private function deleteDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            is_dir("$dir/$f") ? $this->deleteDir("$dir/$f") : unlink("$dir/$f");
        }
        rmdir($dir);
    }

    /** 一張可以報到的預約單、一個空閒證件櫃、一張空閒門禁卡 */
    private function prepareCheckIn(): array
    {
        $apply = $this->makeApply('12345678');
        DB::table('doorplates')->insert(['id' => 1, 'doorplate' => 1, 'floor' => 5, 'household' => 1, 'status' => 1, 'company_name' => '宏昇', 'created_at' => now(), 'updated_at' => now()]);
        $slot = GuestSlot::query()->create(['name' => 'A01', 'status' => GuestSlot::STATUS_FREE]);
        DB::table('access_cards')->insert([
            'card_number' => '1234588888', 'access_number' => 1, 'person_id' => 'V001', 'status' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$apply, $slot];
    }

    /** 產生一張真的 JPEG（約 8 KB 以上），回傳 [二進位, base64] */
    private function fakeJpeg(): array
    {
        $im = imagecreatetruecolor(200, 120);
        for ($i = 0; $i < 400; $i++) {
            imagesetpixel($im, random_int(0, 199), random_int(0, 119), random_int(0, 0xFFFFFF));
        }
        ob_start();
        imagejpeg($im, null, 90);
        $bin = ob_get_clean();

        return [$bin, base64_encode($bin)];
    }

    private function done(array $headers, GuestApply $apply, GuestSlot $slot, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/factory/guest/done', [
            'kiosk_id' => 'KIOSK-01', 'id' => $apply->id, 'slot' => $slot->id,
            'consent_form' => 1, 'guest_name' => '王小明',
        ] + $extra, $headers);
    }

    private function encFiles(): array
    {
        $dir = $this->storageRoot.'/guest_id_images';

        return is_dir($dir) ? array_values(array_filter(
            iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS))),
            fn ($f) => $f->isFile()
        )) : [];
    }

    private function actingAdmin(): User
    {
        $user = new User(['name' => '測試管理員']);
        $user->id = 7;

        return $user;
    }

    public function test_總開關關閉時欄位被忽略且報到照常成功(): void
    {
        config(['guest.id_store_enabled' => false]);
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        [, $b64] = $this->fakeJpeg();

        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_number' => 'F128264419', 'guest_id_image' => $b64])
            ->assertStatus(201);

        $this->assertSame(0, GuestIdDocument::query()->count());
        $this->assertSame([], $this->encFiles());
    }

    public function test_開關開啟時報到會加密留存並產生脫敏值(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        [$bin, $b64] = $this->fakeJpeg();

        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_number' => 'F128264419', 'guest_id_image' => $b64])
            ->assertStatus(201);

        $this->assertSame(GuestApply::STATUS_CHECKED_IN, $apply->fresh()->reservation_status);

        $doc = GuestIdDocument::query()->where('guest_applies_id', $apply->id)->firstOrFail();
        $this->assertSame('王小明', $doc->guest_name); // 姓名不屬敏感資料，明文儲存
        $this->assertSame('F1******19', $doc->guest_id_number_masked);

        // 資料庫裡證件號碼不得出現明文，姓名則是明文
        $raw = json_encode(DB::table('guest_id_documents')->first(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('F128264419', $raw);
        $this->assertStringContainsString('王小明', $raw);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('guest_id_documents', 'guest_name_masked'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('guest_id_documents', 'guest_name_enc'));

        // 影像檔存在、副檔名 .enc、內容不是 JPEG 明文
        $files = $this->encFiles();
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.enc', $files[0]->getFilename());
        $blob = file_get_contents($files[0]->getPathname());
        $this->assertStringNotContainsString(substr($bin, 0, 16), $blob);
        $this->assertSame('image/jpeg', $doc->image_mime);
    }

    public function test_影像不合法在報到前就回422且不報到(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        $h = $this->bearer($app, $key);

        $this->done($h, $apply, $slot, ['guest_id_number' => 'F128264419', 'guest_id_image' => '!!!不是base64!!!'])->assertStatus(422);
        $this->done($h, $apply, $slot, ['guest_id_number' => 'F128264419', 'guest_id_image' => base64_encode('<?php echo 1;')])->assertStatus(422);

        $this->assertSame(GuestApply::STATUS_NOTIFIED, $apply->fresh()->reservation_status);
        $this->assertSame(0, GuestIdDocument::query()->count());
    }

    public function test_超過大小上限回422(): void
    {
        config(['guest.id_image_max_kb' => 1]);
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        [, $b64] = $this->fakeJpeg();

        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_number' => 'F128264419', 'guest_id_image' => $b64])
            ->assertStatus(422);
    }

    public function test_報到失敗時預先寫出的影像檔會被清掉(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        $slot->update(['status' => GuestSlot::STATUS_USED]); // 證件櫃使用中 → 404
        [, $b64] = $this->fakeJpeg();

        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_number' => 'F128264419', 'guest_id_image' => $b64])
            ->assertStatus(404);

        $this->assertSame([], $this->encFiles());
        $this->assertSame(0, GuestIdDocument::query()->count());
    }

    public function test_查看明文與影像會解密並寫入查看日誌(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        [$bin, $b64] = $this->fakeJpeg();
        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_number' => 'F128264419', 'guest_id_image' => $b64])->assertStatus(201);

        $service = app(GuestIdService::class);
        $admin = $this->actingAdmin();

        $info = $service->info($apply->id, $admin, '10.0.0.9', 'UnitTest/1.0');
        $this->assertSame('王小明', $info['guest_name']);
        $this->assertSame('F128264419', $info['guest_id_number']);

        $img = $service->image($apply->id, $admin, '10.0.0.9', 'UnitTest/1.0');
        $this->assertSame('image/jpeg', $img['mime']);
        $this->assertSame($bin, base64_decode($img['image_base64']));

        $logs = GuestIdViewLog::query()->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame([7, '測試管理員', $apply->id, $apply->reservation_id, 'view_info', 'success', '10.0.0.9'],
            [$logs[0]->user_id, $logs[0]->user_name, $logs[0]->guest_applies_id, $logs[0]->reservation_id, $logs[0]->action, $logs[0]->result, $logs[0]->ip]);
        // 日誌記「查看了誰」：被查看者快照（姓名、證件類型、脫敏證件號），不是欄位清單
        $this->assertSame(['王小明', 'twid', 'F1******19'], [$logs[0]->guest_name, $logs[0]->guest_id_type, $logs[0]->guest_id_number_masked]);
        $this->assertNotNull($logs[0]->guest_id_document_id);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('guest_id_view_logs', 'fields'));
        $this->assertSame('view_image', $logs[1]->action);
        $this->assertNotNull($logs[1]->created_at);
    }

    public function test_查無資料也會留日誌且回404(): void
    {
        $service = app(GuestIdService::class);
        $apply = $this->makeApply('99999999'); // 沒有身分證資料

        foreach ([[$apply->id, 'no_doc'], [999999, 'no_apply']] as [$id]) {
            try {
                $service->info($id, $this->actingAdmin(), '10.0.0.9', null);
                $this->fail('應該丟出 404');
            } catch (\RuntimeException $e) {
                $this->assertSame(404, $e->getCode());
            }
        }

        $this->assertSame(2, GuestIdViewLog::query()->where('result', 'not_found')->count());
    }

    public function test_查看日誌不可修改或刪除(): void
    {
        $log = GuestIdViewLog::query()->create([
            'guest_applies_id' => 1, 'action' => 'view_info', 'result' => 'success', 'created_at' => now(),
        ]);

        $this->expectException(\LogicException::class);
        $log->update(['result' => 'error']);
    }

    public function test_到期清除會刪密文與影像檔但保留查看日誌(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        [, $b64] = $this->fakeJpeg();
        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_number' => 'F128264419', 'guest_id_image' => $b64])->assertStatus(201);
        app(GuestIdService::class)->info($apply->id, $this->actingAdmin(), '10.0.0.9', null);

        $this->assertCount(1, $this->encFiles());

        app(GuestIdService::class)->purgeByApplyIds([$apply->id]);

        $this->assertSame(0, GuestIdDocument::query()->count());
        $this->assertSame([], $this->encFiles());
        $this->assertSame(1, GuestIdViewLog::query()->count());
    }

    public function test_離線補傳佇列只存密文不留明文(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply] = $this->prepareCheckIn();
        [, $b64] = $this->fakeJpeg();
        DB::statement('CREATE TABLE IF NOT EXISTS guest_kiosk_reconnect (id integer primary key autoincrement, kiosk_id varchar, reservation_id varchar, event_type integer, event_time datetime, json_file text, status integer default 0, created_at datetime, updated_at datetime)');

        $this->postJson('/api/factory/guest/done/offline', [
            'kiosk_id' => 'KIOSK-01',
            'data' => [[
                'reservation_id' => $apply->reservation_id, 'card_number' => '1234588888', 'slot' => 1,
                'guest_name' => '王小明', 'consent_form' => 1, 'check_in_at' => '2026-12-22 11:08:12',
                'guest_id_number' => 'F128264419', 'guest_id_image' => $b64,
            ]],
        ], $this->bearer($app, $key))->assertOk();

        $queued = (string) DB::table('guest_kiosk_reconnect')->value('json_file');
        $this->assertStringNotContainsString('F128264419', $queued);
        $this->assertStringNotContainsString(substr($b64, 0, 40), $queued);
        $this->assertStringContainsString('id_doc', $queued);
        $this->assertCount(1, $this->encFiles());
    }

    public function test_護照類型脫敏並加密護照號碼且可解密(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        [$bin, $b64] = $this->fakeJpeg();

        // 護照類型：只取 passport_number；同時誤傳的 guest_id_number 要被忽略
        $this->done($this->bearer($app, $key), $apply, $slot, [
            'guest_id_type' => 'passport', 'passport_number' => '312345678', 'guest_id_number' => 'F128264419', 'guest_id_image' => $b64,
        ])->assertStatus(201);

        $doc = GuestIdDocument::query()->where('guest_applies_id', $apply->id)->firstOrFail();
        $this->assertSame('passport', $doc->guest_id_type);
        $this->assertSame('31*****78', $doc->passport_number_masked);
        $this->assertNull($doc->guest_id_number_masked);
        $this->assertNull($doc->guest_id_number_enc);

        $raw = json_encode(DB::table('guest_id_documents')->first(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('312345678', $raw);
        $this->assertStringNotContainsString('F128264419', $raw);

        $this->adminHttp();
        $this->getJson("/api/guest/records/{$apply->id}/id-info")
            ->assertOk()
            ->assertJsonPath('data.guest_id_type', 'passport')
            ->assertJsonPath('data.passport_number', '312345678')
            ->assertJsonPath('data.guest_id_number', null)
            ->assertJsonPath('data.guest_name', '王小明');

        // 日誌只記實際查看的欄位
        $log = GuestIdViewLog::query()->where('action', 'view_info')->firstOrFail();
        $this->assertSame(['王小明', 'passport', '31*****78'], [$log->guest_name, $log->guest_id_type, $log->guest_id_number_masked]);

        $this->getJson("/api/guest/records/{$apply->id}")->assertOk()
            ->assertJsonPath('data.id_type', 'passport')
            ->assertJsonPath('data.passport_number_masked', '31*****78')
            ->assertJsonPath('data.id_number_masked', null);

        $res = $this->getJson("/api/guest/records/{$apply->id}/id-image")->assertOk();
        $this->assertSame($bin, base64_decode($res->json('data.image_base64')));
    }

    public function test_健保卡使用證件號碼欄位且預設類型為身分證(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();

        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_type' => 'insurance', 'guest_id_number' => '123456789012'])->assertStatus(201);

        $doc = GuestIdDocument::query()->firstOrFail();
        $this->assertSame('insurance', $doc->guest_id_type);
        $this->assertSame('12********12', $doc->guest_id_number_masked);
        $this->assertNull($doc->passport_number_enc);

        // 沒帶類型 → twid
        [$apply2, $slot2] = [$this->makeApply('22222222'), GuestSlot::query()->create(['name' => 'A02', 'status' => GuestSlot::STATUS_FREE])];
        DB::table('access_cards')->insert(['card_number' => '1234588889', 'access_number' => 2, 'person_id' => 'V002', 'status' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->done($this->bearer($app, $key), $apply2, $slot2, ['guest_id_number' => 'A123456789'])->assertStatus(201);
        $this->assertSame('twid', GuestIdDocument::query()->where('guest_applies_id', $apply2->id)->value('guest_id_type'));
    }

    public function test_無效證件類型回422且不報到(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();

        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_type' => 'driver', 'guest_id_number' => 'F128264419'])->assertStatus(422);

        $this->assertSame(GuestApply::STATUS_NOTIFIED, $apply->fresh()->reservation_status);
    }

    public function test_護照類型沒帶護照號碼回422且不報到(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        [, $b64] = $this->fakeJpeg();
        $h = $this->bearer($app, $key);

        // 沒帶、空白、只帶影像或只帶身分證號，都不算
        foreach ([[], ['passport_number' => '   '], ['guest_id_image' => $b64], ['guest_id_number' => 'F128264419']] as $extra) {
            $this->done($h, $apply, $slot, ['guest_id_type' => 'passport'] + $extra)->assertStatus(422);
        }

        $this->assertSame(GuestApply::STATUS_NOTIFIED, $apply->fresh()->reservation_status);
        $this->assertSame(0, GuestIdDocument::query()->count());
        $this->assertSame([], $this->encFiles());
    }

    public function test_總開關關閉時護照欄位同樣被忽略(): void
    {
        config(['guest.id_store_enabled' => false]);
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();

        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_type' => 'driver', 'passport_number' => '312345678'])->assertStatus(201);

        $this->assertSame(0, GuestIdDocument::query()->count());
    }

    public function test_日誌可查某人的資料被誰看過且資料被清除後仍保有快照(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        [, $b64] = $this->fakeJpeg();
        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_number' => 'F128264419', 'guest_id_image' => $b64])->assertStatus(201);

        $service = app(GuestIdService::class);
        $alice = $this->actingAdmin();
        $bob = new User(['name' => '另一位管理員']);
        $bob->id = 9;
        $service->info($apply->id, $alice, '10.0.0.1', null);
        $service->info($apply->id, $bob, '10.0.0.2', null);
        $service->image($apply->id, $bob, '10.0.0.2', null);

        $this->adminHttp();

        // 某人的資料被誰看過：用被查看者姓名查
        $res = $this->getJson('/api/guest/id-view-logs?guest_name='.urlencode('小明'))->assertOk()->assertJsonPath('data.total', 3);
        $this->assertEqualsCanonicalizing([7, 9, 9], array_column($res->json('data.items'), 'user_id'));
        $this->assertSame(['王小明'], array_values(array_unique(array_column($res->json('data.items'), 'guest_name'))));

        // 某個帳號看過誰的資料
        $this->getJson('/api/guest/id-view-logs?user_id=9')->assertOk()->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.items.0.guest_id_number_masked', 'F1******19')
            ->assertJsonPath('data.items.0.ip', '10.0.0.2');
        $this->getJson('/api/guest/id-view-logs?guest_name='.urlencode('不存在的人'))->assertOk()->assertJsonPath('data.total', 0);

        // 證件資料到期清除後，日誌仍留有被查看者快照
        $service->purgeByApplyIds([$apply->id]);
        $this->assertSame(0, GuestIdDocument::query()->count());
        $this->getJson('/api/guest/id-view-logs?guest_name='.urlencode('王小明'))->assertOk()->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.items.0.guest_name', '王小明');
    }

    public function test_列表與詳情顯示脫敏證件資訊也會留日誌(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_type' => 'passport', 'passport_number' => '312345678'])->assertStatus(201);
        // 另一位已報到、但沒有留存證件資料的訪客：畫面上沒有證件資訊，不記
        $noDoc = $this->makeApply('33333333', GuestApply::STATUS_CHECKED_IN);

        $this->adminHttp();

        $res = $this->getJson('/api/guest/records?per_page=-1')->assertOk();
        $this->assertCount(2, $res->json('data.items'));

        $logs = GuestIdViewLog::query()->where('action', 'view_list')->get();
        $this->assertCount(1, $logs);
        $this->assertSame([7, '測試管理員', $apply->id, '王小明', 'passport', '31*****78', 'success'],
            [$logs[0]->user_id, $logs[0]->user_name, $logs[0]->guest_applies_id, $logs[0]->guest_name, $logs[0]->guest_id_type, $logs[0]->guest_id_number_masked, $logs[0]->result]);
        $this->assertNotNull($logs[0]->guest_id_document_id);
        $this->assertNotNull($logs[0]->created_at);

        // 詳情：有證件資料記一筆 view_detail；沒有的不記
        $this->getJson("/api/guest/records/{$apply->id}")->assertOk();
        $this->getJson("/api/guest/records/{$noDoc->id}")->assertOk();
        $this->assertSame(1, GuestIdViewLog::query()->where('action', 'view_detail')->count());

        // 每次顯示都記（列表再看一次就再一筆）
        $this->getJson('/api/guest/records?per_page=10')->assertOk();
        $this->assertSame(2, GuestIdViewLog::query()->where('action', 'view_list')->count());

        // 日誌查詢可用 action 區分解密／非解密，也能用姓名查「某人的資料被誰看過」
        $this->getJson('/api/guest/id-view-logs?action=view_list')->assertOk()->assertJsonPath('data.total', 2);
        $this->getJson('/api/guest/id-view-logs?guest_name='.urlencode('王小明'))->assertOk()->assertJsonPath('data.total', 3);
        $this->getJson('/api/guest/id-view-logs?action=bogus')->assertStatus(422);
    }

    public function test_按帳號彙總每個帳號做了什麼(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        [, $b64] = $this->fakeJpeg();
        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_number' => 'F128264419', 'guest_id_image' => $b64])->assertStatus(201);

        $service = app(GuestIdService::class);
        $alice = $this->actingAdmin();            // id 7：解密查看號碼＋影像各一次，另有一次查無資料
        $bob = new User(['name' => '小李']);      // id 9：只看列表
        $bob->id = 9;
        $service->info($apply->id, $alice, '10.0.0.1', null);
        $service->image($apply->id, $alice, '10.0.0.5', null);
        try {
            $service->info(999999, $alice, '10.0.0.1', null);
        } catch (\RuntimeException) {
        }
        $service->logMaskedView([GuestApply::query()->with('idDocument')->find($apply->id)], 'view_list', $bob, '10.0.0.2', null);

        $this->adminHttp();
        $res = $this->getJson('/api/guest/id-view-logs/summary')->assertOk()->assertJsonPath('data.total', 2);

        // 解密次數多的排前面
        $items = $res->json('data.items');
        $this->assertSame([7, 9], array_column($items, 'user_id'));
        $this->assertSame(
            ['測試管理員', 3, 1, 1, 0, 0, 1, 1, 1, 2],
            [$items[0]['user_name'], $items[0]['total'], $items[0]['decrypt_info_count'], $items[0]['decrypt_image_count'], $items[0]['list_count'], $items[0]['detail_count'],
                $items[0]['distinct_decrypted_guests'], $items[0]['failed_count'], $items[0]['distinct_guests'], $items[0]['distinct_ips']]
        );
        $this->assertSame(['小李', 1, 0, 0, 1, 0, 0, 0, 1, 1], [$items[1]['user_name'], $items[1]['total'], $items[1]['decrypt_info_count'], $items[1]['decrypt_image_count'],
            $items[1]['list_count'], $items[1]['detail_count'], $items[1]['distinct_decrypted_guests'], $items[1]['failed_count'], $items[1]['distinct_guests'], $items[1]['distinct_ips']]);
        $this->assertNotNull($items[0]['first_at']);
        $this->assertNotNull($items[0]['last_at']);

        // 只看單一帳號、日期範圍
        $this->getJson('/api/guest/id-view-logs/summary?user_id=9')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/guest/id-view-logs/summary?date_from='.now()->addDay()->toDateString())->assertOk()->assertJsonPath('data.total', 0);
        // 該帳號的明細
        $this->getJson('/api/guest/id-view-logs?user_id=7')->assertOk()->assertJsonPath('data.total', 3);
    }

    public function test_匯出不含證件資訊所以不記日誌(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_number' => 'F128264419'])->assertStatus(201);

        $this->adminHttp();
        $this->get('/api/guest/records?export=1')->assertOk();

        $this->assertSame(0, GuestIdViewLog::query()->count());
    }

    public function test_日誌寫入失敗不會讓列表打不開(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_number' => 'F128264419'])->assertStatus(201);
        $this->adminHttp();

        \Illuminate\Support\Facades\Schema::drop('guest_id_view_logs');
        \Illuminate\Support\Facades\Log::spy();

        $this->getJson('/api/guest/records?per_page=-1')->assertOk()->assertJsonPath('data.items.0.id_number_masked', 'F1******19');
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->withArgs(fn ($m) => str_contains($m, '查看日誌寫入失敗'))->once();
    }

    /** 後台路由：略過 JWT／權限碼（另有專屬測試），以假登入者直接打 HTTP，驗證控制器與路由本身 */
    private function adminHttp(): static
    {
        $admin = $this->actingAdmin();
        $this->app['router']->aliasMiddleware('jwt.auth', FakeAdminAuth::class);
        FakeAdminAuth::$user = $admin;

        return $this->withoutMiddleware(\App\Support\Http\Middleware\EnsurePermission::class);
    }

    public function test_後台路由可解密回傳並列出查看日誌(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        [$bin, $b64] = $this->fakeJpeg();
        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_number' => 'F128264419', 'guest_id_image' => $b64])->assertStatus(201);

        $this->adminHttp();

        $this->getJson("/api/guest/records/{$apply->id}/id-info")
            ->assertOk()
            ->assertJsonPath('data.guest_name', '王小明')
            ->assertJsonPath('data.guest_id_number', 'F128264419');

        $res = $this->getJson("/api/guest/records/{$apply->id}/id-image")->assertOk()->assertJsonPath('data.mime', 'image/jpeg');
        $this->assertSame($bin, base64_decode($res->json('data.image_base64')));

        $this->getJson("/api/guest/id-view-logs?guest_applies_id={$apply->id}")
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.items.0.action', 'view_image')
            ->assertJsonPath('data.items.0.user_name', '測試管理員')
            ->assertJsonPath('data.items.1.action', 'view_info');

        $this->getJson('/api/guest/records/999999/id-info')->assertStatus(404);
    }

    public function test_訪客記錄詳情只回脫敏值不含明文(): void
    {
        [$app, $key] = $this->makeApp(['guest.*']);
        [$apply, $slot] = $this->prepareCheckIn();
        $this->done($this->bearer($app, $key), $apply, $slot, ['guest_id_number' => 'F128264419'])->assertStatus(201);

        $this->adminHttp();

        $res = $this->getJson("/api/guest/records/{$apply->id}")->assertOk()
            ->assertJsonPath('data.id_name', '王小明')
            ->assertJsonPath('data.id_number_masked', 'F1******19')
            ->assertJsonPath('data.has_id_image', false);
        $this->assertStringNotContainsString('F128264419', $res->getContent());
    }
}

class FakeAdminAuth
{
    public static ?User $user = null;

    public function handle($request, \Closure $next)
    {
        $request->attributes->set('auth_user', self::$user);
        $request->attributes->set('auth_portal_id', 1);

        return $next($request);
    }
}
