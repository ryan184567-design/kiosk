<?php

/* *****************************************
File: FactoryAdvertisementTest.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-12-04
Description: 訪客機廣告同步接口與服務測試：同步清單（過濾、順序、版本）、素材下載、新增／替換／排序／刪除
***************************************** */

namespace Tests\Feature\Factory;

use App\Api\Advertisement\Models\Advertisement;
use App\Api\Advertisement\Services\AdvertisementService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class FactoryAdvertisementTest extends FactoryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate', [
            '--database' => 'sqlite', '--force' => true, '--realpath' => true,
            '--path' => [base_path('database/migrations/2026_12_04_100000_create_advertisements_table.php')],
        ]);
        DB::table('modules')->insert(['code' => 'advertisement', 'name' => 'advertisement', 'is_core' => false, 'is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('site_modules')->insert(['site_id' => 1, 'module_code' => 'advertisement', 'enabled_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        Storage::fake(AdvertisementService::DISK);
    }

    /** 最小的合法 PNG（1x1） */
    private function png(string $name = 'a.png'): UploadedFile
    {
        $bin = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

        return $this->upload($name, $bin);
    }

    /** 以真實檔案內容建立上傳檔（Laravel 的 fake 檔 MIME 只看副檔名，無法測內容偵測） */
    private function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'ad_');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function service(): AdvertisementService
    {
        return app(AdvertisementService::class);
    }

    private function headers(): array
    {
        [$app, $key] = $this->makeApp(['advertisement.*']);

        return $this->bearer($app, $key);
    }

    public function test_sync_returns_ordered_filtered_manifest_and_version(): void
    {
        $a = $this->service()->create($this->png(), ['title' => 'A']);
        $b = $this->service()->create($this->png(), ['title' => 'B', 'kiosk_ids' => ['kiosk-02']]);
        $c = $this->service()->create($this->png(), ['title' => 'C', 'duration' => 5, 'weekdays' => [1, 3]]);
        $this->service()->create($this->png(), ['title' => 'off', 'is_enabled' => false]);
        $this->service()->create($this->png(), ['title' => 'expired', 'end_at' => now()->subDay()->format('Y-m-d H:i:s')]);
        $this->service()->reorder([$c->id, $a->id]);

        $h = $this->headers();
        $res = $this->getJson('/api/factory/advertisement/sync?kiosk_id=KIOSK-01', $h)->assertOk();

        $this->assertSame(['C', 'A'], array_column($res->json('data.items'), 'title'));
        $this->assertSame([1, 2], array_column($res->json('data.items'), 'order'));
        $this->assertSame(10, $res->json('data.items.1.duration'));
        $this->assertSame(5, $res->json('data.items.0.duration'));
        $this->assertSame([1, 3], $res->json('data.items.0.schedule.weekdays'));
        $this->assertTrue($res->json('data.changed'));
        $this->assertStringContainsString('kiosk_id=KIOSK-01', $res->json('data.items.0.file_url'));

        // 指定 KIOSK-02 的廣告只有 KIOSK-02 看得到（小寫設定會轉大寫）
        $res2 = $this->getJson('/api/factory/advertisement/sync?kiosk_id=KIOSK-02', $h)->assertOk();
        $this->assertContains('B', array_column($res2->json('data.items'), 'title'));

        // 帶相同版本 → 不重送清單
        $version = $res->json('data.version');
        $same = $this->getJson('/api/factory/advertisement/sync?kiosk_id=KIOSK-01&version='.$version, $h)->assertOk();
        $this->assertFalse($same->json('data.changed'));
        $this->assertArrayNotHasKey('items', $same->json('data'));

        // 內容變動 → 版本改變
        $this->service()->update($a->id, ['title' => 'A2']);
        $this->assertNotSame($version, $this->getJson('/api/factory/advertisement/sync?kiosk_id=KIOSK-01', $h)->json('data.version'));
    }

    public function test_sync_requires_kiosk_id_and_scope(): void
    {
        $this->getJson('/api/factory/advertisement/sync', $this->headers())->assertStatus(422);

        [$app, $key] = $this->makeApp(['guest.*']);
        $this->getJson('/api/factory/advertisement/sync?kiosk_id=KIOSK-01', $this->bearer($app, $key))->assertStatus(403);
        $this->getJson('/api/factory/advertisement/sync?kiosk_id=KIOSK-01')->assertStatus(401);
    }

    public function test_download_streams_file_with_range_and_rejects_unavailable(): void
    {
        $ad = $this->service()->create($this->png(), ['title' => 'A']);
        $other = $this->service()->create($this->png(), ['title' => 'B', 'kiosk_ids' => ['KIOSK-09']]);
        $h = $this->headers();

        $res = $this->get("/api/factory/advertisement/files/{$ad->id}?kiosk_id=KIOSK-01", $h)->assertOk();
        $this->assertSame('image/png', $res->headers->get('Content-Type'));
        $this->assertSame('"'.$ad->sha256.'"', $res->headers->get('ETag'));
        $this->assertSame($ad->sha256, hash('sha256', file_get_contents($res->baseResponse->getFile()->getPathname())));

        $this->get("/api/factory/advertisement/files/{$ad->id}?kiosk_id=KIOSK-01", $h + ['Range' => 'bytes=0-9'])->assertStatus(206);

        $this->get("/api/factory/advertisement/files/{$other->id}?kiosk_id=KIOSK-01", $h)->assertStatus(404);
        $this->get('/api/factory/advertisement/files/9999?kiosk_id=KIOSK-01', $h)->assertStatus(404);
        $this->service()->update($ad->id, ['is_enabled' => false]);
        $this->get("/api/factory/advertisement/files/{$ad->id}?kiosk_id=KIOSK-01", $h)->assertStatus(404);
    }

    public function test_upload_validates_real_content_not_extension(): void
    {
        $this->expectException(RuntimeException::class);
        $this->service()->create($this->upload('evil.png', '<?php echo 1;'), ['title' => 'x']);
    }

    public function test_video_is_detected_and_size_limits_apply(): void
    {
        // 最小 MP4 檔頭（ftyp box）：偵測為 video/mp4
        $mp4 = hex2bin('0000001C667479706D703432000000006D70343269736F6D').str_repeat("\0", 64);
        $ad = $this->service()->create($this->upload('v.mp4', $mp4), ['title' => 'V']);
        $this->assertSame('video', $ad->media_type);
        $this->assertNull($ad->duration);
        $this->assertSame('video/mp4', $ad->mime_type);

        // 圖片超過 10 MB 拒絕
        $bigPng = $this->upload('big.png', base64_decode('iVBORw0KGgo=').str_repeat("\0", 10 * 1024 * 1024));
        $this->expectException(RuntimeException::class);
        $this->service()->create($bigPng, ['title' => 'big']);
    }

    public function test_schedule_validation_rules(): void
    {
        $ad = $this->service()->create($this->png(), ['title' => 'A']);

        foreach ([
            ['start_at' => '2026-12-10 00:00:00', 'end_at' => '2026-12-09 00:00:00'],
            ['daily_start' => '09:00'],
            ['daily_start' => '09:00', 'daily_end' => '09:00'],
        ] as $bad) {
            try {
                $this->service()->update($ad->id, $bad);
                $this->fail('應該拒絕：'.json_encode($bad));
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        // 跨午夜允許；七天全選等同每天
        $ok = $this->service()->update($ad->id, ['daily_start' => '22:00', 'daily_end' => '06:00', 'weekdays' => [1, 2, 3, 4, 5, 6, 7]]);
        $this->assertNull($ok->weekdays);
    }

    public function test_reorder_replace_and_delete_manage_files(): void
    {
        $a = $this->service()->create($this->png(), ['title' => 'A']);
        $b = $this->service()->create($this->png(), ['title' => 'B']);
        $c = $this->service()->create($this->png(), ['title' => 'C']);
        $this->assertSame([1, 2, 3], [$a->sort, $b->sort, $c->sort]);

        $this->service()->reorder([$c->id]);
        $this->assertSame(['C', 'A', 'B'], Advertisement::query()->orderBy('sort')->pluck('title')->all());

        $oldPath = $a->file_path;
        $new = $this->service()->replaceFile($a->id, $this->png('new.png'));
        $this->assertNotSame($oldPath, $new->file_path);
        Storage::disk(AdvertisementService::DISK)->assertMissing($oldPath);
        Storage::disk(AdvertisementService::DISK)->assertExists($new->file_path);

        $this->service()->delete($a->id);
        Storage::disk(AdvertisementService::DISK)->assertMissing($new->file_path);
        $this->assertNull(Advertisement::query()->find($a->id));
    }

    public function test_admin_endpoints_upload_update_reorder_and_not_found(): void
    {
        // 認證與權限由 jwt.auth / permission.api 負責，這裡只驗接口本身的驗證與回應
        $this->withoutMiddleware();

        $res = $this->post('/api/advertisements', [
            'file' => $this->png(),
            'title' => '新品',
            'weekdays' => [1, 2],
            'daily_start' => '09:00',
            'daily_end' => '18:00',
            'kiosk_ids' => ['kiosk-01'],
        ], ['Accept' => 'application/json'])->assertOk();
        $id = $res->json('data.id');

        $this->getJson("/api/advertisements/{$id}")->assertOk()
            ->assertJsonPath('data.media_type', 'image')
            ->assertJsonPath('data.kiosk_ids', ['KIOSK-01'])
            ->assertJsonPath('data.weekdays', [1, 2]);

        // 缺素材、時段只填一半、不存在的 id
        $this->postJson('/api/advertisements', ['title' => 'x'])->assertStatus(422);
        $this->putJson("/api/advertisements/{$id}", ['daily_end' => null, 'daily_start' => '10:00'])->assertStatus(422);
        $this->getJson('/api/advertisements/9999')->assertStatus(404);
        $this->putJson('/api/advertisements/order', ['ids' => [9999]])->assertStatus(404);

        // 傳 null 清除選填欄位；沒帶的欄位不動
        $this->putJson("/api/advertisements/{$id}", ['kiosk_ids' => null, 'daily_start' => null, 'daily_end' => null])->assertOk();
        $this->getJson("/api/advertisements/{$id}")->assertJsonPath('data.kiosk_ids', [])->assertJsonPath('data.title', '新品');

        $this->getJson('/api/advertisements?per_page=-1')->assertOk()->assertJsonPath('data.total', 1);
        $this->get("/api/advertisements/{$id}/file")->assertOk();
        $this->deleteJson("/api/advertisements/{$id}")->assertOk();
        $this->deleteJson("/api/advertisements/{$id}")->assertStatus(404);
    }
}
