<?php

/* *****************************************
File: GuestIdController.php
Author: cliffdean
Date: 2026-12-22
Description: 訪客身分證資料查看接口（僅 admin 端口）：解密證件號碼、解密影像、查看日誌
***************************************** */

namespace App\Api\Guest\Controllers;

use App\Api\Guest\Models\GuestIdViewLog;
use App\Api\Guest\Services\GuestIdService;
use App\Support\Api\Concerns\MapsServiceExceptions;
use App\Support\Api\Concerns\PaginationHelper;
use App\Support\Http\Controllers\BaseApiController;
use Illuminate\Http\Request;
use RuntimeException;

// 權限碼不發給公司端口的角色（GuestCompanyMember::*_CODES 不含這三個），Service 內另有公司端口的第二道防線。
// 每次查看（含查無資料、解密失敗）都會寫 guest_id_view_logs。
class GuestIdController extends BaseApiController
{
    use MapsServiceExceptions;
    use PaginationHelper;

    /**
     * @api-method GET
     * @api-path /api/guest/records/{id}/id-info
     * @api-tag GuestRecord
     * @api-summary 查看訪客證件姓名與號碼（解密）
     * @api-description
     * 取得單筆訪客記錄留存的證件號碼（身分證／健保卡號、護照號碼）明文，姓名為明文儲存一併回傳。**每次呼叫都會寫入查看日誌**（誰、何時、IP、查看哪一筆的哪些欄位）。
     * 只有 admin 端口、且被授權 `api.guest.idInfo` 的角色可用，公司端口一律回 404。
     * 沒有留存身分證資料（總開關關閉、或訪客機未傳）回 404。
     * @api-portal admin
     * @api-no-request-body
     * @api-response-field data.id int 預約單ID
     * @api-response-field data.reservation_id string 預約單號
     * @api-response-field data.guest_id_type string 證件類型 twid／passport／insurance
     * @api-response-field data.guest_name string 證件人姓名（明文儲存，非敏感資料）
     * @api-response-field data.guest_id_number string 身分證／健保卡號（明文），護照類型為 null
     * @api-response-field data.passport_number string 護照號碼（明文），非護照類型為 null
     */
    public function idInfo(int $id, Request $request, GuestIdService $service)
    {
        try {
            return $this->success($service->info($id, $this->currentUser($request), $request->ip(), $request->userAgent()));
        } catch (RuntimeException $e) {
            return $this->failFromService($e);
        }
    }

    /**
     * @api-method GET
     * @api-path /api/guest/records/{id}/id-image
     * @api-tag GuestRecord
     * @api-summary 查看訪客身分證影像（解密）
     * @api-description
     * 取得單筆訪客記錄的身分證影像，由後端解密後以 base64 回傳（金鑰只在伺服器，前端不解密）。
     * 前端顯示：`<img src="data:{mime};base64,{image_base64}">`。**每次呼叫都會寫入查看日誌**。
     * 只有 admin 端口、且被授權 `api.guest.idImage` 的角色可用，公司端口一律回 404。沒有影像回 404。
     * @api-portal admin
     * @api-no-request-body
     * @api-response-field data.id int 預約單ID
     * @api-response-field data.reservation_id string 預約單號
     * @api-response-field data.mime string 影像 MIME，image/jpeg 或 image/png
     * @api-response-field data.image_base64 string 影像 base64（不含 data URL 前綴）
     */
    public function idImage(int $id, Request $request, GuestIdService $service)
    {
        try {
            return $this->success($service->image($id, $this->currentUser($request), $request->ip(), $request->userAgent()));
        } catch (RuntimeException $e) {
            return $this->failFromService($e);
        }
    }

    /**
     * @api-method GET
     * @api-path /api/guest/id-view-logs/summary
     * @api-tag GuestRecord
     * @api-summary 證件資料查看日誌：按帳號彙總
     * @api-description
     * 每個帳號在期間內對證件資料做了什麼：解密查看證件號碼／影像各幾次、列表／詳情顯示脫敏資訊各幾次、
     * 查看了幾位不同的人、最早與最後操作時間、用過幾個 IP、失敗（查無資料／解密失敗）幾次。
     * 解密次數多的帳號排在前面，方便資料外洩時先從最可疑的帳號查起；要看某帳號的明細，
     * 用 `GET /api/guest/id-view-logs?user_id=` 帶該帳號的 `user_id`。
     * @api-portal admin
     * @api-query-field user_id int 只看這個帳號，選填
     * @api-query-field date_from string 起始日期 YYYY-MM-DD，選填
     * @api-query-field date_to string 結束日期 YYYY-MM-DD，選填，不可早於 date_from
     * @api-query-field page int 頁碼，選填，預設 1
     * @api-query-field per_page int 每頁筆數，選填，預設 10，-1 代表不分頁，最大 200
     * @api-no-request-body
     * @api-response-field data.items[].user_id int 帳號ID
     * @api-response-field data.items[].user_name string 帳號名稱
     * @api-response-field data.items[].total int 操作總次數（含失敗）
     * @api-response-field data.items[].decrypt_info_count int 解密查看證件號碼次數
     * @api-response-field data.items[].decrypt_image_count int 解密查看證件影像次數
     * @api-response-field data.items[].list_count int 列表顯示脫敏證件資訊次數（每位被看到的人算一次）
     * @api-response-field data.items[].detail_count int 詳情顯示脫敏證件資訊次數
     * @api-response-field data.items[].distinct_guests int 查看過幾位不同的人（含脫敏）
     * @api-response-field data.items[].distinct_decrypted_guests int 解密查看過幾位不同的人
     * @api-response-field data.items[].failed_count int 失敗次數（查無資料、解密失敗）
     * @api-response-field data.items[].distinct_ips int 使用過幾個不同 IP
     * @api-response-field data.items[].first_at datetime 期間內最早操作時間
     * @api-response-field data.items[].last_at datetime 期間內最後操作時間
     * @api-response-field data.total int 帳號數
     * @api-response-field data.per_page int 每頁筆數
     * @api-response-field data.current_page int 目前頁碼
     */
    public function idViewLogSummary(Request $request, GuestIdService $service)
    {
        $data = $this->validateInput($request, [
            'user_id' => 'nullable|integer|min:1',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:date_from',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:-1|max:200',
        ]);

        $perPage = (int) ($data['per_page'] ?? 10);

        $result = $this->paginateOrGet(
            $service->logSummary($data['date_from'] ?? null, $data['date_to'] ?? null, isset($data['user_id']) ? (int) $data['user_id'] : null),
            $perPage === 0 ? 10 : $perPage,
            (int) ($data['page'] ?? 1),
        );

        $result['items'] = collect($result['items'])->map(fn ($r) => [
            'user_id' => $r->user_id,
            'user_name' => $r->user_name,
            'total' => (int) $r->total,
            'decrypt_info_count' => (int) $r->decrypt_info_count,
            'decrypt_image_count' => (int) $r->decrypt_image_count,
            'list_count' => (int) $r->list_count,
            'detail_count' => (int) $r->detail_count,
            'distinct_guests' => (int) $r->distinct_guests,
            'distinct_decrypted_guests' => (int) $r->distinct_decrypted_guests,
            'failed_count' => (int) $r->failed_count,
            'distinct_ips' => (int) $r->distinct_ips,
            'first_at' => $r->first_at,
            'last_at' => $r->last_at,
        ])->all();

        return $this->success($result);
    }

    /**
     * @api-method GET
     * @api-path /api/guest/id-view-logs
     * @api-tag GuestRecord
     * @api-summary 身分證資料查看日誌
     * @api-description
     * 查詢「誰（操作者、IP）在什麼時間，解密查看了誰（被查看者）的證件資料」，由新到舊排序，供資料外洩時追查。
     * 被查看者的姓名、證件類型、脫敏證件號是**查看當下的快照**，之後證件資料被清除，日誌仍能回答「某人的資料有誰看過」。
     * - 查「某人的資料被誰看過」：用 `guest_name`（被查看者姓名，模糊）、`reservation_id` 或 `guest_applies_id`
     * - 查「某個帳號看過誰的資料」：用 `user_id`
     * - 操作分兩類：解密查看（`view_info`、`view_image`，看到明文）與非解密查看（`view_list`、`view_detail`，畫面上是脫敏後的證件資訊）；兩類都會記錄，用 `action` 篩選
     * 日誌只增不改、不可刪除。
     * @api-portal admin
     * @api-dict guest_id_view_action view_info=解密查看證件號碼,view_image=解密查看證件影像,view_list=列表顯示脫敏證件資訊,view_detail=詳情顯示脫敏證件資訊
     * @api-dict guest_id_view_result success=成功,not_found=查無資料,error=解密失敗
     * @api-query-field guest_applies_id int 預約單ID，選填
     * @api-query-field reservation_id string 預約單號，選填
     * @api-query-field guest_name string 被查看者姓名（模糊），選填，最長 100 字
     * @api-query-field user_id int 操作者（查看的人）ID，選填
     * @api-query-field action dict:guest_id_view_action 查看動作，選填
     * @api-query-field date_from string 起始日期 YYYY-MM-DD，選填
     * @api-query-field date_to string 結束日期 YYYY-MM-DD，選填，不可早於 date_from
     * @api-query-field page int 頁碼，選填，預設 1
     * @api-query-field per_page int 每頁筆數，選填，預設 10，-1 代表不分頁，最大 200
     * @api-no-request-body
     * @api-response-field data.items[].id int 日誌ID
     * @api-response-field data.items[].user_id int 操作者（查看的人）ID
     * @api-response-field data.items[].user_name string 操作者名稱（當下快照）
     * @api-response-field data.items[].ip string 操作者 IP
     * @api-response-field data.items[].guest_applies_id int 被查看者的預約單ID
     * @api-response-field data.items[].reservation_id string 被查看者的預約單號
     * @api-response-field data.items[].guest_id_document_id int 被查看的證件資料ID，查無資料時為 null
     * @api-response-field data.items[].guest_name string 被查看者姓名（當下快照），查無資料時為 null
     * @api-response-field data.items[].guest_id_type string 被查看者證件類型 twid／passport／insurance
     * @api-response-field data.items[].guest_id_number_masked string 被查看者脫敏證件號（例 F1******19）
     * @api-response-field data.items[].action dict:guest_id_view_action 查看動作
     * @api-response-field data.items[].result dict:guest_id_view_result 結果
     * @api-response-field data.items[].ip string 操作者 IP
     * @api-response-field data.items[].created_at datetime 查看時間
     * @api-response-field data.total int 總筆數
     * @api-response-field data.per_page int 每頁筆數
     * @api-response-field data.current_page int 目前頁碼
     */
    public function idViewLogs(Request $request, GuestIdService $service)
    {
        $data = $this->validateInput($request, [
            'guest_applies_id' => 'nullable|integer|min:1',
            'reservation_id' => 'nullable|string|max:50',
            'guest_name' => 'nullable|string|max:100',
            'user_id' => 'nullable|integer|min:1',
            'action' => 'nullable|string|in:'.implode(',', GuestIdViewLog::ACTIONS),
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:date_from',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:-1|max:200',
        ]);

        $perPage = (int) ($data['per_page'] ?? 10);

        $result = $this->paginateOrGet(
            $service->logs(
                isset($data['guest_applies_id']) ? (int) $data['guest_applies_id'] : null,
                $data['reservation_id'] ?? null,
                $data['guest_name'] ?? null,
                isset($data['user_id']) ? (int) $data['user_id'] : null,
                $data['action'] ?? null,
                $data['date_from'] ?? null,
                $data['date_to'] ?? null,
            ),
            $perPage === 0 ? 10 : $perPage,
            (int) ($data['page'] ?? 1),
        );

        $result['items'] = collect($result['items'])->map(fn (GuestIdViewLog $l) => [
            'id' => $l->id,
            'user_id' => $l->user_id,
            'user_name' => $l->user_name,
            'guest_applies_id' => $l->guest_applies_id,
            'reservation_id' => $l->reservation_id,
            'guest_id_document_id' => $l->guest_id_document_id,
            'guest_name' => $l->guest_name,
            'guest_id_type' => $l->guest_id_type,
            'guest_id_number_masked' => $l->guest_id_number_masked,
            'action' => $l->action,
            'result' => $l->result,
            'ip' => $l->ip,
            'created_at' => $l->created_at?->toDateTimeString(),
        ])->all();

        return $this->success($result);
    }
}
