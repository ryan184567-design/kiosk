<?php

/* *****************************************
File: AdvertisementController.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-12-04
Description: 後台廣告管理接口：素材上傳（圖片、影片）、播放順序與播放時間設定
***************************************** */

namespace App\Api\Advertisement\Controllers;

use App\Api\Advertisement\Models\Advertisement;
use App\Api\Advertisement\Services\AdvertisementService;
use App\Support\Api\Concerns\MapsServiceExceptions;
use App\Support\Api\Concerns\PaginationHelper;
use App\Support\Api\ErrorCode;
use App\Support\Http\Controllers\BaseApiController;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

class AdvertisementController extends BaseApiController
{
    use MapsServiceExceptions;
    use PaginationHelper;

    /** 執行 Service 動作，業務例外轉成統一錯誤回應（找不到 404、其餘 422） */
    private function guard(Closure $action)
    {
        try {
            return $action();
        } catch (RuntimeException $e) {
            return $this->failFromService($e);
        }
    }

    /** 素材檔案的驗證規則：實際類型與大小以 Service 依伺服器偵測的 MIME 為準，這裡只先擋非檔案與超過影片上限者 */
    private const FILE_RULE = 'required|file|max:'.Advertisement::MAX_VIDEO_KB;

    /**
     * 上傳在進到驗證之前就被 PHP 擋下時（超過 upload_max_filesize / post_max_size），
     * Laravel 只會說「上傳失敗」或「file 必填」，看不出原因，這裡先檢查並明確說明。
     */
    private function uploadError(Request $request)
    {
        $serverLimit = $this->formatBytes(min(
            (int) ini_parse_quantity((string) ini_get('upload_max_filesize')) ?: PHP_INT_MAX,
            (int) ini_parse_quantity((string) ini_get('post_max_size')) ?: PHP_INT_MAX,
        ));
        $postMax = (int) ini_parse_quantity((string) ini_get('post_max_size'));
        $file = $request->file('file');

        $tooLarge = ($file && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true))
            || (! $file && $postMax > 0 && (int) $request->server('CONTENT_LENGTH') > $postMax);

        if ($tooLarge) {
            return $this->fail(ErrorCode::VALIDATION_FAILED, __('api.advertisement.upload_too_large', [
                'server' => $serverLimit,
                'image' => Advertisement::MAX_IMAGE_KB / 1024,
                'video' => Advertisement::MAX_VIDEO_KB / 1024,
            ]), 422);
        }

        if ($file && $file->getError() !== UPLOAD_ERR_OK) {
            return $this->fail(ErrorCode::VALIDATION_FAILED, __('api.advertisement.upload_failed', ['reason' => $file->getErrorMessage()]), 422);
        }

        return null;
    }

    private function formatBytes(int $bytes): string
    {
        return $bytes >= PHP_INT_MAX ? '不限' : ($bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : round($bytes / 1024).' KB');
    }

    /** 播放設定欄位（新增與修改共用） */
    private function settingRules(): array
    {
        return [
            'title' => 'string|max:100',
            'duration' => 'nullable|integer|min:1|max:3600',
            // 'is_enabled' => 'boolean',
            // 'start_at' => 'nullable|date_format:Y-m-d H:i:s',
            // 'end_at' => 'nullable|date_format:Y-m-d H:i:s',
            'daily_start' => 'nullable|date_format:H:i',
            'daily_end' => 'nullable|date_format:H:i',
            'weekdays' => 'nullable|array|max:7',
            'weekdays.*' => 'integer|between:1,7',
            'kiosk_ids' => 'nullable|array|max:100',
            'kiosk_ids.*' => ['string', 'regex:/^[A-Za-z0-9_-]{1,32}$/'],
        ];
    }

    /**
     * @api-method GET
     * @api-path /api/advertisements
     * @api-tag Advertisement
     * @api-summary 列出廣告
     * @api-description
     * 依播放順序（`sort`）由小到大列出所有廣告，含已停用與已過期者。
     * 分頁參數 `per_page=-1` 代表不分頁，回傳全部。
     * @api-dict advertisement_media_type image=圖片,video=影片
     * @api-portal admin
     * @api-query-field page int optional 頁碼（預設 1）
     * @api-query-field per_page int optional 每頁筆數，-1 代表全部，未傳則為 10
     * @api-query-field media_type dict:advertisement_media_type optional 素材類型，未傳則回傳全部
     * @api-query-field is_enabled int optional 是否啟用，0 或 1，未傳則回傳全部
     * @api-query-field keyword string optional 廣告名稱關鍵字
     * @api-response-field data.items[].id int 廣告ID
     * @api-response-field data.items[].title string 廣告名稱
     * @api-response-field data.items[].media_type dict:advertisement_media_type 素材類型
     * @api-response-field data.items[].mime_type string 素材 MIME
     * @api-response-field data.items[].file_size int 素材大小（bytes）
     * @api-response-field data.items[].original_name string 上傳時的原始檔名
     * @api-response-field data.items[].duration int 播放秒數：圖片為顯示秒數；影片為空代表播放完整長度
     * @api-response-field data.items[].sort int 播放順序，小的先播
     * @api-response-field data.items[].is_enabled bool 是否啟用
     * @api-response-field data.items[].start_at string 有效期間起 YYYY-MM-DD HH:mm:ss，空為不限
     * @api-response-field data.items[].end_at string 有效期間迄 YYYY-MM-DD HH:mm:ss，空為不限
     * @api-response-field data.items[].daily_start string 每日播放時段起 HH:mm，空為全天
     * @api-response-field data.items[].daily_end string 每日播放時段迄 HH:mm，起大於迄代表跨午夜，空為全天
     * @api-response-field data.items[].weekdays array 播放星期（1=週一…7=週日），空為每天
     * @api-response-field data.items[].kiosk_ids array 指定播放的訪客機編號，空為全部訪客機
     * @api-response-field data.items[].created_at string 建立時間
     * @api-response-field data.total int 總筆數
     * @api-response-field data.per_page int 每頁筆數，-1 代表不分頁
     * @api-response-field data.current_page int 目前頁碼
     */
    public function index(Request $request, AdvertisementService $service)
    {
        $data = $this->validateInput($request, [
            'page' => 'nullable|int|min:1',
            'per_page' => 'nullable|int|min:-1|max:200',
            'media_type' => ['nullable', 'string', Rule::in([Advertisement::TYPE_IMAGE, Advertisement::TYPE_VIDEO])],
            'is_enabled' => 'nullable|int|in:0,1',
            'keyword' => 'nullable|string|max:100',
        ]);

        $perPage = (int) ($data['per_page'] ?? 10);

        $result = $this->paginateOrGet(
            $service->list($data['media_type'] ?? null, isset($data['is_enabled']) ? (bool) $data['is_enabled'] : null, $data['keyword'] ?? null),
            $perPage === 0 ? 10 : $perPage,
            (int) ($data['page'] ?? 1),
        );

        $result['items'] = collect($result['items'])->map(fn (Advertisement $ad) => $this->present($ad))->all();

        return $this->success($result);
    }

    /**
     * @api-method GET
     * @api-path /api/advertisements/{id}
     * @api-tag Advertisement
     * @api-summary 取得廣告
     * @api-description 取得單一廣告的素材資訊與播放設定，欄位同列表。
     * @api-dict advertisement_media_type image=圖片,video=影片
     * @api-portal admin
     * @api-response-field data.id int 廣告ID
     * @api-response-field data.title string 廣告名稱
     * @api-response-field data.media_type dict:advertisement_media_type 素材類型
     * @api-response-field data.mime_type string 素材 MIME
     * @api-response-field data.file_size int 素材大小（bytes）
     * @api-response-field data.original_name string 上傳時的原始檔名
     * @api-response-field data.duration int 播放秒數：圖片為顯示秒數；影片為空代表播放完整長度
     * @api-response-field data.sort int 播放順序，小的先播
     * @api-response-field data.is_enabled bool 是否啟用
     * @api-response-field data.start_at string 有效期間起，空為不限
     * @api-response-field data.end_at string 有效期間迄，空為不限
     * @api-response-field data.daily_start string 每日播放時段起 HH:mm，空為全天
     * @api-response-field data.daily_end string 每日播放時段迄 HH:mm，空為全天
     * @api-response-field data.weekdays array 播放星期（1=週一…7=週日），空為每天
     * @api-response-field data.kiosk_ids array 指定播放的訪客機編號，空為全部訪客機
     * @api-response-field data.created_at string 建立時間
     */
    public function show(int $id, AdvertisementService $service)
    {
        return $this->guard(fn () => $this->success($this->present($service->find($id))));
    }

    /**
     * @api-method POST
     * @api-path /api/advertisements
     * @api-tag Advertisement
     * @api-summary 新增廣告（上傳素材）
     * @api-description
     * 以 multipart/form-data 上傳一則廣告：素材檔案加上播放設定。播放順序自動排在最後，之後用「調整播放順序」修改。
     * - 素材：圖片 jpg／png／gif／webp（單檔上限 10 MB）、影片 mp4／webm（單檔上限 300 MB）；類型以伺服器偵測的檔案內容為準，不看副檔名。
     * - `duration`：圖片的顯示秒數，未填預設 10 秒；影片未填代表播放完整長度。
     * - 播放時間（皆選填，不填代表不限制，各條件同時成立才會播放）：`start_at`／`end_at` 有效期間；`daily_start`／`daily_end` 每日時段，必須成對填寫，起大於迄代表跨午夜（例 22:00～06:00）；`weekdays` 播放星期，1=週一…7=週日。
     * - `kiosk_ids`：指定只在哪些訪客機播放，不填為全部訪客機。
     * - 陣列欄位用 `weekdays[]=1&weekdays[]=2` 的形式傳送；伺服器端 PHP 的 `upload_max_filesize`／`post_max_size` 需大於影片上限。
     * @api-portal admin
     * @api-request-field file file 素材檔案（圖片或影片，multipart/form-data）
     * @api-request-field title string 廣告名稱，最多 100 字
     * @api-request-field duration int 播放秒數，選填，1～3600
     * @api-request-field is_enabled bool 是否啟用，選填，預設 true
     * @api-request-field start_at string 有效期間起 YYYY-MM-DD HH:mm:ss，選填
     * @api-request-field end_at string 有效期間迄 YYYY-MM-DD HH:mm:ss，選填，不可早於起
     * @api-request-field daily_start string 每日播放時段起 HH:mm，選填，需與 daily_end 成對
     * @api-request-field daily_end string 每日播放時段迄 HH:mm，選填，需與 daily_start 成對
     * @api-request-field weekdays array 播放星期，選填，元素為 1～7
     * @api-request-field kiosk_ids array 指定訪客機編號，選填，例 ["KIOSK-01"]
     * @api-request-example
     * (multipart/form-data，欄位 file 為檔案本體，無法用 JSON 表示；其餘欄位例：title=新品上市&duration=8&start_at=2026-12-10 00:00:00&daily_start=09:00&daily_end=18:00&weekdays[]=1&weekdays[]=2&kiosk_ids[]=KIOSK-01)
     * @api-response-field data.id int 新增的廣告ID
     * @api-response-field data.sort int 播放順序
     */
    public function store(Request $request, AdvertisementService $service)
    {
        if ($error = $this->uploadError($request)) {
            return $error;
        }

        $data = $this->validateInput($request, ['file' => self::FILE_RULE] + $this->settingRules() + ['title' => 'required|string|max:100']);

        return $this->guard(function () use ($request, $service, $data) {
            $ad = $service->create($request->file('file'), collect($data)->except('file')->all());

            return $this->success(['id' => $ad->id, 'sort' => $ad->sort]);
        });
    }

    /**
     * @api-method PUT
     * @api-path /api/advertisements/{id}
     * @api-tag Advertisement
     * @api-summary 修改廣告播放設定
     * @api-description
     * 修改名稱與播放設定，只更新有傳入的欄位；傳 `null` 可清除選填欄位（例如 `kiosk_ids: null` 改為全部訪客機）。
     * 不含素材與順序：換素材用「替換廣告素材」，改順序用「調整播放順序」。
     * 欄位意義同新增。
     * @api-portal admin
     * @api-request-field title string 廣告名稱，選填
     * @api-request-field duration int 播放秒數，選填，可為 null
     * @api-request-field is_enabled bool 是否啟用，選填
     * @api-request-field start_at string 有效期間起，選填，可為 null
     * @api-request-field end_at string 有效期間迄，選填，可為 null
     * @api-request-field daily_start string 每日播放時段起 HH:mm，選填，可為 null
     * @api-request-field daily_end string 每日播放時段迄 HH:mm，選填，可為 null
     * @api-request-field weekdays array 播放星期，選填，可為 null
     * @api-request-field kiosk_ids array 指定訪客機編號，選填，可為 null
     * @api-request-example
     * {"title":"新品上市","is_enabled":true,"start_at":"2026-12-10 00:00:00","end_at":"2026-12-31 23:59:59","daily_start":"09:00","daily_end":"18:00","weekdays":[1,2,3,4,5],"kiosk_ids":null}
     * @api-response-empty
     */
    public function update(Request $request, int $id, AdvertisementService $service)
    {
        $data = $this->validateInput($request, $this->settingRules());

        // 只更新請求有帶的欄位（含明確傳 null 清除）
        return $this->guard(function () use ($service, $id, $data, $request) {
            $service->update($id, array_intersect_key($data, $request->all()));

            return $this->success();
        });
    }

    /**
     * @api-method POST
     * @api-path /api/advertisements/{id}/file
     * @api-tag Advertisement
     * @api-summary 替換廣告素材
     * @api-description
     * 以 multipart/form-data 上傳新素材取代原本的檔案，播放設定與順序不變；素材類型可以從圖片改為影片（反之亦然）。
     * 限制同新增。訪客機下次同步時會因 `sha256` 改變而重新下載。
     * @api-dict advertisement_media_type image=圖片,video=影片
     * @api-portal admin
     * @api-request-field file file 素材檔案（圖片或影片，multipart/form-data）
     * @api-request-example
     * (multipart/form-data，欄位 file 為檔案本體，無法用 JSON 表示)
     * @api-response-field data.media_type dict:advertisement_media_type 新素材的類型
     * @api-response-field data.sha256 string 新素材的 SHA-256
     */
    public function replaceFile(Request $request, int $id, AdvertisementService $service)
    {
        if ($error = $this->uploadError($request)) {
            return $error;
        }

        $this->validateInput($request, ['file' => self::FILE_RULE]);

        return $this->guard(function () use ($service, $id, $request) {
            $ad = $service->replaceFile($id, $request->file('file'));

            return $this->success(['media_type' => $ad->media_type, 'sha256' => $ad->sha256]);
        });
    }

    /**
     * @api-method PUT
     * @api-path /api/advertisements/order
     * @api-tag Advertisement
     * @api-summary 調整播放順序
     * @api-description
     * 依 `ids` 的先後順序重排播放順序（第一個最先播）。沒有列在 `ids` 的廣告排在這些之後，維持原本的相對順序；
     * 因此前端拖曳後送出完整清單即可，只送部分清單也不會弄亂其餘廣告。`ids` 中有不存在的廣告ID 回 HTTP 404。
     * @api-portal admin
     * @api-request-field ids array 廣告ID 清單，依希望的播放順序排列
     * @api-request-example
     * {"ids":[3,1,2]}
     * @api-response-empty
     */
    public function reorder(Request $request, AdvertisementService $service)
    {
        $data = $this->validateInput($request, [
            'ids' => 'required|array|min:1|max:500',
            'ids.*' => 'integer|min:1',
        ]);

        return $this->guard(function () use ($service, $data) {
            $service->reorder($data['ids']);

            return $this->success();
        });
    }

    /**
     * @api-method DELETE
     * @api-path /api/advertisements/{id}
     * @api-tag Advertisement
     * @api-summary 刪除廣告
     * @api-description 刪除廣告並移除素材檔案；訪客機下次同步後不再播放。只想暫停播放請改用修改設定停用。
     * @api-portal admin
     * @api-no-request-body
     * @api-response-empty
     */
    public function destroy(int $id, AdvertisementService $service)
    {
        return $this->guard(function () use ($service, $id) {
            $service->delete($id);

            return $this->success();
        });
    }

    /**
     * @api-method GET
     * @api-path /api/advertisements/{id}/file
     * @api-tag Advertisement
     * @api-summary 預覽廣告素材
     * @api-description 回傳素材檔案本身（非 JSON），供後台預覽；需帶登入 Token，前端以 fetch 取得 blob 後顯示。
     * @api-portal admin
     * @api-response-empty
     */
    public function file(int $id, AdvertisementService $service)
    {
        return $this->guard(function () use ($service, $id) {
            $ad = $service->find($id);

            return response()->file($service->absolutePath($ad), ['Content-Type' => $ad->mime_type, 'Cache-Control' => 'private, max-age=0']);
        });
    }

    private function present(Advertisement $ad): array
    {
        return [
            'id' => $ad->id,
            'title' => $ad->title,
            'media_type' => $ad->media_type,
            'mime_type' => $ad->mime_type,
            'file_size' => $ad->file_size,
            'original_name' => $ad->original_name,
            'duration' => $ad->duration,
            'sort' => $ad->sort,
            'is_enabled' => $ad->is_enabled,
            'start_at' => $ad->start_at?->format('Y-m-d H:i:s'),
            'end_at' => $ad->end_at?->format('Y-m-d H:i:s'),
            'daily_start' => $ad->daily_start,
            'daily_end' => $ad->daily_end,
            'weekdays' => $ad->weekdays ?: [],
            'kiosk_ids' => $ad->kiosk_ids ?: [],
            'created_at' => $ad->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
