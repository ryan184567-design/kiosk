<?php

/* *****************************************
File: GuestIdController.php
Author: cliffdean
Date: 2026-12-22
Description: 訪客身分證資料查看接口（僅 admin 端口）：解密姓名／身分證號、解密影像、查看日誌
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
     * 取得單筆訪客記錄留存的證件人姓名與身分證號明文。**每次呼叫都會寫入查看日誌**（誰、何時、IP、查看哪一筆的哪些欄位）。
     * 只有 admin 端口、且被授權 `api.guest.idInfo` 的角色可用，公司端口一律回 404。
     * 沒有留存身分證資料（總開關關閉、或訪客機未傳）回 404。
     * @api-portal admin
     * @api-no-request-body
     * @api-response-field data.id int 預約單ID
     * @api-response-field data.reservation_id string 預約單號
     * @api-response-field data.guest_id_type string 證件類型 twid／passport／insurance
     * @api-response-field data.guest_name string 證件人姓名（明文）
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
     * @api-path /api/guest/id-view-logs
     * @api-tag GuestRecord
     * @api-summary 身分證資料查看日誌
     * @api-description
     * 查詢誰在什麼時間查看了哪一筆訪客的哪些身分證資料，由新到舊排序。日誌只增不改、不可刪除。
     * @api-portal admin
     * @api-dict guest_id_view_action view_info=查看姓名及身分證號,view_image=查看身分證影像
     * @api-dict guest_id_view_result success=成功,not_found=查無資料,error=解密失敗
     * @api-query-field guest_applies_id int 預約單ID，選填
     * @api-query-field reservation_id string 預約單號，選填
     * @api-query-field user_id int 操作者ID，選填
     * @api-query-field action dict:guest_id_view_action 查看動作，選填
     * @api-query-field date_from string 起始日期 YYYY-MM-DD，選填
     * @api-query-field date_to string 結束日期 YYYY-MM-DD，選填，不可早於 date_from
     * @api-query-field page int 頁碼，選填，預設 1
     * @api-query-field per_page int 每頁筆數，選填，預設 10，-1 代表不分頁，最大 200
     * @api-no-request-body
     * @api-response-field data.items[].id int 日誌ID
     * @api-response-field data.items[].user_id int 操作者ID
     * @api-response-field data.items[].user_name string 操作者名稱（當下快照）
     * @api-response-field data.items[].guest_applies_id int 預約單ID
     * @api-response-field data.items[].reservation_id string 預約單號
     * @api-response-field data.items[].action dict:guest_id_view_action 查看動作
     * @api-response-field data.items[].fields array 查看的欄位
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
            'user_id' => 'nullable|integer|min:1',
            'action' => 'nullable|string|in:'.GuestIdViewLog::ACTION_INFO.','.GuestIdViewLog::ACTION_IMAGE,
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
            'action' => $l->action,
            'fields' => $l->fields,
            'result' => $l->result,
            'ip' => $l->ip,
            'created_at' => $l->created_at?->toDateTimeString(),
        ])->all();

        return $this->success($result);
    }
}
