<?php

/* *****************************************
File: FactoryAdvertisementController.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-12-04
Description: 訪客機廣告同步接口（App 認證 + scope 授權）：取得廣告清單、下載素材，讓訪客機離線也能播放
***************************************** */

namespace App\Api\Advertisement\Controllers;

use App\Api\Advertisement\Services\AdvertisementService;
use App\Api\Guest\Middleware\EnsureKioskId;
use App\Support\Api\Concerns\MapsServiceExceptions;
use App\Support\Http\Controllers\BaseApiController;
use Illuminate\Http\Request;
use RuntimeException;

// 機器接口標註慣例見 FactoryAuthController 開頭與 DEVELOP.MD 12.9。所有訪客機共用同一個 App，
// 是哪一台一律看請求帶的 kiosk_id（GET 放 query string；路由群組的 EnsureKioskId 已檢查）。
class FactoryAdvertisementController extends BaseApiController
{
    use MapsServiceExceptions;

    /**
     * @api-method GET
     * @api-path /api/factory/advertisement/sync
     * @api-tag Factory
     * @api-summary 訪客機同步廣告清單
     * @api-portal *
     * @api-auth app
     * @api-scope advertisement.sync
     * @api-dict advertisement_media_type image=圖片,video=影片
     * @api-description
     * 查詢參數必須帶 `kiosk_id`（訪客機編號，例 `KIOSK-01`），未帶或格式錯誤回 422。
     * 回傳這台訪客機「目前與未來」會用到的全部廣告，已依播放順序排好；已停用、已過期、不屬於這台訪客機的廣告不會出現。
     * **現在不在播放時段的廣告也會給**，讓訪客機先把素材抓回去，離線時才能依本機時間自行判斷要不要播。
     *
     * 建議流程：
     * 1. 訪客機定時（例如每 5 分鐘，或開機時）呼叫本接口，帶上上次拿到的 `version`。
     * 2. `changed` 為 `false`：清單沒變，不需處理（回應不含 `items`）。
     * 3. `changed` 為 `true`：逐筆比對本機素材——本機沒有、或 `sha256` 不同的，用 `file_url` 下載（需帶同一組 App Token），下載後驗證 `sha256`；
     *    本機有但清單已沒有的素材可以刪除。**全部素材都下載驗證成功後，才記下新的 `version` 並切換播放清單**，中途失敗就保留舊清單，下次再試。
     * 4. 播放時依本機時間逐筆檢查 `schedule`，**所有條件同時成立**才播放：目前在 `start_at`～`end_at` 之間（空為不限）；
     *    今天的星期在 `weekdays` 內（1=週一…7=週日，空為每天）；目前時間在 `daily_start`～`daily_end` 內（空為全天，起大於迄為跨午夜，例 22:00～06:00）。
     *    符合的廣告依 `order` 由小到大輪播；圖片顯示 `duration` 秒，影片 `duration` 為空時播放完整長度。
     * 5. 訪客機可用 `server_time` 校時，避免本機時鐘不準造成播放時段誤判。
     * @api-query-field kiosk_id string 訪客機編號，必填，例 KIOSK-01；英數字、底線、連字號，最多 32 字
     * @api-query-field version string optional 訪客機目前持有的清單版本（上次回應的 version），相同則回 changed=false
     * @api-response-field data.changed bool 清單是否有變動（false 時不含 items）
     * @api-response-field data.version string 清單版本，內容有任何變動就會不同
     * @api-response-field data.server_time string 伺服器時間 YYYY-MM-DD HH:mm:ss，可用來校時
     * @api-response-field data.items array 廣告清單，已依播放順序排好；changed=false 時沒有這個欄位
     * @api-response-field data.items[].id int 廣告ID
     * @api-response-field data.items[].title string 廣告名稱
     * @api-response-field data.items[].order int 播放順序，由 1 起，小的先播
     * @api-response-field data.items[].media_type dict:advertisement_media_type 素材類型
     * @api-response-field data.items[].mime_type string 素材 MIME
     * @api-response-field data.items[].file_url string 素材下載網址（已帶 kiosk_id），需帶 App Token
     * @api-response-field data.items[].file_size int 素材大小（bytes）
     * @api-response-field data.items[].sha256 string 素材 SHA-256，用來驗證下載結果與判斷素材是否更新
     * @api-response-field data.items[].duration int 播放秒數：圖片為顯示秒數；影片為空代表播放完整長度
     * @api-response-field data.items[].schedule.start_at string 有效期間起 YYYY-MM-DD HH:mm:ss，空為不限
     * @api-response-field data.items[].schedule.end_at string 有效期間迄 YYYY-MM-DD HH:mm:ss，空為不限
     * @api-response-field data.items[].schedule.daily_start string 每日播放時段起 HH:mm，空為全天
     * @api-response-field data.items[].schedule.daily_end string 每日播放時段迄 HH:mm，空為全天
     * @api-response-field data.items[].schedule.weekdays array 播放星期（1=週一…7=週日），空為每天
     */
    public function sync(Request $request, AdvertisementService $service)
    {
        $data = $this->validateInput($request, ['version' => 'nullable|string|max:64']);

        $manifest = $service->manifest(EnsureKioskId::of($request));
        $changed = ($data['version'] ?? null) !== $manifest['version'];

        return $this->success([
            'changed' => $changed,
            'version' => $manifest['version'],
            'server_time' => $manifest['server_time'],
        ] + ($changed ? ['items' => $manifest['items']] : []));
    }

    /**
     * @api-method GET
     * @api-path /api/factory/advertisement/files/{id}
     * @api-tag Factory
     * @api-summary 訪客機下載廣告素材
     * @api-portal *
     * @api-auth app
     * @api-scope advertisement.file
     * @api-description
     * 回傳素材檔案本身（非 JSON），網址由同步清單的 `file_url` 提供，查詢參數必須帶 `kiosk_id`。
     * 支援 HTTP `Range` 請求，大型影片下載中斷後可續傳。已停用、已過期、不屬於這台訪客機或不存在的廣告回 HTTP 404。
     * 回應標頭 `ETag` 為素材的 SHA-256。
     * @api-query-field kiosk_id string 訪客機編號，必填，例 KIOSK-01
     * @api-response-empty
     */
    public function file(Request $request, int $id, AdvertisementService $service)
    {
        try {
            $ad = $service->downloadable($id, EnsureKioskId::of($request));
        } catch (RuntimeException $e) {
            return $this->failFromService($e);
        }

        return response()->file($service->absolutePath($ad), [
            'Content-Type' => $ad->mime_type,
            'ETag' => '"'.$ad->sha256.'"',
            'Cache-Control' => 'private, max-age=0',
        ]);
    }
}
