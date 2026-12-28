<?php

/* *****************************************
File: FactoryGuestApplyController.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-11-19
Description: 訪客機專用的訪客預約接口（App 認證 + scope 授權），業務邏輯沿用 GuestApplyService
***************************************** */

namespace App\Api\Guest\Controllers;

use App\Api\Access\Models\AccessCard;
use App\Api\Guest\Models\Guest;
use App\Api\Guest\Models\GuestApply;
use App\Api\Guest\Models\GuestSlot;
use App\Api\Guest\Models\GuestKioskReconnect;
use App\Api\Guest\Middleware\EnsureKioskId;

use App\Api\Guest\Services\GuestApplyService;
use App\Api\Guest\Services\GuestIdService;
use App\Api\Guest\Services\GuestSlotService;

use App\Support\Api\Concerns\PaginationHelper;
use App\Support\Api\Concerns\MapsServiceExceptions;
use App\Support\Http\Controllers\BaseApiController;
use Carbon\Carbon;
use Illuminate\Http\Request;
use RuntimeException;

// 機器接口標註慣例見 FactoryAuthController 開頭與 DEVELOP.MD 12.9：@api-auth app + @api-scope，
// 權限由路由上的 factory.scope:xxx 聲明，兩者要一致。
class FactoryGuestApplyController extends BaseApiController
{
    use MapsServiceExceptions;
    use PaginationHelper;

    /**
     * @api-method GET
     * @api-path /api/factory/guest/applies
     * @api-tag Factory
     * @api-summary 以速通碼查詢訪客預約記錄
     * @api-portal *
     * @api-auth app
     * @api-scope guest.apply.read
     * @api-description
     * query string 必須帶 `kiosk_id`（訪客機編號，例 `KIOSK-01`），未帶或格式錯誤回 422。
     * 訪客機以速通碼查詢「今天、已通知」的預約單，只回傳訪客機需要的欄位。
     * 查無資料（速通碼錯誤、非今天、狀態不符、已取消）回 404。
     * 查詢參數（query string）：`fast_pass_code`（必填，速通碼），例如 `GET /api/factory/guest/applies?kiosk_id=KIOSK-01&fast_pass_code=12345678`。
     * @api-query-field kiosk_id string 訪客機編號，必填，例 KIOSK-01～KIOSK-04；英數字、底線、連字號，最多 32 字，未帶或格式錯誤回 422
     * @api-query-field fast_pass_code string 速通碼
     * @api-response-field data.id int 預約單ID
     * @api-response-field data.reservation_id string 預約單號
     * @api-response-field data.host_name string 受訪人
     * @api-response-field data.host_company_name string 受訪公司名稱，門牌不存在時為 null
     * @api-response-field data.guest_count int 訪客人數
     * @api-response-field data.visitor array 來訪者明細
     * @api-response-field data.visitor[].id int 來訪者ID
     * @api-response-field data.visitor[].guest_name string 來訪者姓名
     * @api-response-field data.visitor[].guest_company_name string 公司名稱，未填為 null
     * @api-response-field data.visitor[].guest_phone string 手機號碼
     */
    public function index(Request $request, GuestApplyService $service)
    {
        $data = $this->validateInput($request, [
            'fast_pass_code' => 'required|string|max:20',
        ]);

        try {
            $apply = $service->check($data['fast_pass_code']);
        } catch (RuntimeException $e) {
            return $this->failFromService($e);
        }

        return $this->success($this->present($apply));
    }


    /**
     * @api-method POST
     * @api-path /api/factory/guest/create
     * @api-tag Factory
     * @api-summary 現場訪客機新增訪客預約
     * @api-portal *
     * @api-auth app
     * @api-scope guest.apply.create
     * @api-description
     * 請求內容必須帶 `kiosk_id`（訪客機編號，例 `KIOSK-01`），未帶或格式錯誤回 422。
     * 建立一筆現場預約。單號、QR code、速通碼由系統產生，不接受外部傳入；
     * 預約類型固定為 1（現場預約）。現場預約一樣要經受訪公司審核：新增後為 0（待審核），公司審核通過後寄出速通碼通知；
     * 受訪公司設定免審核時直接為 10（已核准）。核准時（含免審核）會依「儀錶板上報設定」上報 `reservation_approved`。
     * - `visit_date`、`visit_start_time`、`visit_end_time`、`guest_count`、`host_name`、`remark`
     * - `is_email_notify`、`is_sms_notify`、`is_auto_remind`、`remind_time`皆為系統寫入
     * @api-request-field kiosk_id string 訪客機編號，必填，例 KIOSK-01～KIOSK-04；英數字、底線、連字號，最多 32 字，未帶或格式錯誤回 422
     * @api-request-field doorplate_id int 受訪公司（門牌）ID
     * @api-request-field visit_reason int 拜訪事由，必填
     * @api-request-field visitor array 來訪者名單
     * @api-request-field visitor[].name string 來訪者姓名，必填，最長 100 字
     * @api-request-field visitor[].company_name string 公司名稱，必填，最長 150 字
     * @api-request-field visitor[].phone string 手機號碼，必填，數字、加號與連字號，8～30 字元
     * @api-request-field visitor[].email string Email，必填，需為合法格式，最長 150 字
     * @api-request-example {"kiosk_id":"KIOSK-01","doorplate_id":12,"visit_reason": 1, "visitor":[{"name":"王小明","company_name":"宏昇工程股份有限公司","phone":"0912-345-678","email":"wang@hseng.com.tw"}]}
     * @api-response-empty
     */
    public function create(Request $request, GuestApplyService $service)
    {
        $data = $this->validateInput($request, [
            'doorplate_id' => ['required', 'int', 'exists:site_current.doorplates,id'],
            'visit_reason' => ['required', 'int', 'max:100'],
            'visitor' => ['required', 'array', 'min:1', 'max:10'],
            'visitor.*.name' => ['required', 'string', 'max:100'],
            'visitor.*.company_name' => ['required', 'string', 'max:150'],
            'visitor.*.phone' => ['required', 'string', 'regex:/^[0-9+\-]{8,30}$/'],
            'visitor.*.email' => ['required', 'email', 'max:150'],
        ]);

        $now = now();
        $oneHourLater = $now->copy()->addHour();

        $data['visit_date'] = $now->toDateString();
        $data['visit_start_time'] = $now->format('H:i');
        $data['visit_end_time'] = $oneHourLater->isSameDay($now) ? $oneHourLater->format('H:i') : '23:59';
        $data['guest_count'] = count($data['visitor']);
        $data['host_name'] = '';
        $data['remark'] = '';
        $data['is_email_notify'] = 1;
        $data['is_sms_notify'] = 1;
        $data['is_auto_remind'] = 0;
        $data['remind_time'] = 0;
        $data['reservation_type'] = GuestApply::TYPE_ONSITE;
        $data['reservation_status'] = $service->walkInStatus((int) $data['doorplate_id']);

        $guestApply = $service->create(
            $data['doorplate_id'],
            $data['visit_date'],
            $data['visit_start_time'],
            $data['visit_end_time'],
            $data['guest_count'],
            $data['host_name'],
            $data['visit_reason'],
            $data['remark'],
            $data['is_email_notify'],
            $data['is_sms_notify'],
            $data['is_auto_remind'],
            $data['remind_time'],
            $data['visitor'],
            $data['reservation_type'],
            $data['reservation_status'],
        );

        return $this->success();
    }

    /**
     * @api-method POST
     * @api-path /api/factory/guest/done
     * @api-tag Factory
     * @api-summary 確認訪客後寫入資料
     * @api-portal *
     * @api-auth app
     * @api-scope guest.apply.done
     * @api-description
     * 請求內容必須帶 `kiosk_id`（訪客機編號，例 `KIOSK-01`），未帶或格式錯誤回 422。
     * 訪客在訪客機報到後，寫入登錄的欄位資訊，並回傳門禁卡號與訪客人數
     * 查無資料（預約單查詢不到，狀態不符、證件櫃使用中）回 404。
     * 身分證留存受總開關 `GUEST_ID_STORE_ENABLED` 控制：關閉（預設）時 `guest_id_number`、`guest_id_image` 一律忽略、不落地，接口照常成功；
     * 開啟時姓名、號碼加密並另存脫敏值，影像加密後存檔，影像不合法（非 base64／JPEG／PNG、超過大小）回 422。
     * @api-request-field kiosk_id string 訪客機編號，必填，例 KIOSK-01～KIOSK-04；英數字、底線、連字號，最多 32 字，未帶或格式錯誤回 422
     * @api-request-field id int 預約單ID
     * @api-request-field slot int 證件櫃ID
     * @api-request-field guest_name string 證件人名稱
     * @api-request-field consent_form int 訪客同意書
     * @api-request-field guest_id_type string 證件類型，選填：twid（身分證，預設）、passport（護照）、insurance（健保卡）；其他值回 422
     * @api-request-field guest_id_number string 證件號碼，選填，最長 20 字，twid／insurance 使用。系統加密留存，列表只顯示脫敏值
     * @api-request-field passport_number string 護照號碼，最長 30 字，guest_id_type 為 passport 時必填（未帶回 422）。系統加密留存，列表只顯示脫敏值
     * @api-request-field guest_id_image string 身分證影像（JPEG／PNG）的 base64 字串，選填，可帶 data URL 前綴；解碼後上限由 GUEST_ID_IMAGE_MAX_KB 決定（預設 1024 KB），系統加密後存檔
     * @api-request-example {"kiosk_id":"KIOSK-01","id": 1, "slot": 2, "consent_form": 1, "guest_name": "王大明", "guest_id_type": "twid", "guest_id_number": "F128264419", "guest_id_image": "/9j/4AAQSkZJRgABAQEB..."}
     * @api-response-field data.id int 預約單ID
     * @api-response-field data.reservation_id string 預約單號
     * @api-response-field data.guest_count int 訪客人數
     * @api-response-field data.access_card_no string 門禁卡號
     */
    public function done(Request $request, GuestApplyService $service, GuestIdService $ids)
    {
        $data = $this->validateInput($request, [
            'id' => 'required|int',
            'slot' => 'required|int',
            'guest_name' => 'required|string|max:100',
            'consent_form' => 'required|int|max:1',
            'guest_id_type' => 'nullable|string|max:20',
            'guest_id_number' => 'nullable|string|max:20',
            'passport_number' => 'nullable|string|max:30',
            // 字元數先粗略擋（base64 約為原始大小的 4/3），精確大小與格式由 GuestIdService 解碼後再檢查
            'guest_id_image' => 'nullable|string|max:'.GuestIdService::maxBase64Length(),
        ]);

        // 先驗證並加密身分證資料（總開關關閉時為 null）；影像不合法就在報到前回 422，不會報到到一半
        try {
            $idDoc = $ids->prepare(
                $data['guest_name'],
                $data['guest_id_type'] ?? null,
                $data['guest_id_number'] ?? null,
                $data['passport_number'] ?? null,
                $data['guest_id_image'] ?? null,
                EnsureKioskId::of($request),
            );
        } catch (RuntimeException $e) {
            return $this->failFromService($e);
        }

        try {
            $apply = $service->checkDone(
                $data['id'],
                $data['slot'],
                $data['consent_form'],
                $data['guest_name'],
                $idDoc,
            );
        } catch (RuntimeException $e) {
            $ids->discard($idDoc);
            return $this->failFromService($e);
        } catch (\Throwable $e) {
            $ids->discard($idDoc);
            throw $e;
        }

        return $this->success($this->presentDone($apply), 201);
    }

    /**
     * @api-method POST
     * @api-path /api/factory/guest/leave
     * @api-tag Factory
     * @api-summary 訪客機訪客離場
     * @api-portal *
     * @api-auth app
     * @api-scope guest.apply.leave
     * @api-description
     * 請求內容必須帶 `kiosk_id`（訪客機編號，例 `KIOSK-01`），未帶或格式錯誤回 422。
     * 訪客在訪客機辦離場，使用門禁卡號比對已到的預約單，並將門禁卡號、速通碼、證件櫃清除
     * 查無資料（預約單查詢不到，證件櫃查詢不到）回 404。
     * @api-request-field kiosk_id string 訪客機編號，必填，例 KIOSK-01～KIOSK-04；英數字、底線、連字號，最多 32 字，未帶或格式錯誤回 422
     * @api-request-field card_no string 門禁卡號
     * @api-request-example {"kiosk_id":"KIOSK-01","card_no": "2548932547"}
     * @api-response-empty
     */
    public function leave(Request $request, GuestApplyService $service)
    {
        $data = $this->validateInput($request, [
            'card_no' => 'required|string|max:20',
        ]);

        try {
            $service->leave($data['card_no']);
        } catch (RuntimeException $e) {
            return $this->failFromService($e);
        }

        return $this->success();
    }

    /**
     * @api-method GET
     * @api-path /api/factory/guest/card
     * @api-tag Factory
     * @api-summary 訪客機查詢特殊門禁卡
     * @api-portal *
     * @api-auth app
     * @api-scope guest.apply.card
     * @api-description
     * query string 必須帶 `kiosk_id`（訪客機編號，例 `KIOSK-01`），未帶或格式錯誤回 422。
     * @api-query-field kiosk_id string 訪客機編號，必填，例 KIOSK-01～KIOSK-04；英數字、底線、連字號，最多 32 字，未帶或格式錯誤回 422
     * @api-query-field name string 門禁卡編號前綴，必填
     * @api-query-field page int optional 頁碼（預設 1）
     * @api-query-field per_page int optional 每頁筆數，-1 代表全部（預設 10）
     * @api-response-field data.items[].id int 門禁卡ID
     * @api-response-field data.items[].card_number string 門禁卡號
     * @api-response-field data.items[].person_id string 訪客卡編號
     */
    public function card(Request $request, GuestApplyService $service)
    {
        $data = $this->validateInput($request, [
            'name' => 'required|string|max:20',
            'page' => 'nullable|int|min:1',
            'per_page' => 'nullable|int|min:-1|max:200',
        ]);

        $perPage = (int) ($data['per_page'] ?? 10);

        $result = $this->paginateOrGet(
            $service->spCard($data['name']),
            $perPage === 0 ? 10 : $perPage,
            (int) ($data['page'] ?? 1),
        );

        $result['items'] = collect($result['items'])->map(fn (AccessCard $a) => $this->presentCard($a))->all();

        return $this->success($result);
    }

    /**
     * @api-method GET
     * @api-path /api/factory/guest/data
     * @api-tag Factory
     * @api-summary 訪客機查詢當日預約單
     * @api-portal *
     * @api-auth app
     * @api-scope guest.apply.data
     * @api-description
     * query string 必須帶 `kiosk_id`（訪客機編號，例 `KIOSK-01`），未帶或格式錯誤回 422。
     * @api-query-field kiosk_id string 訪客機編號，必填，例 KIOSK-01～KIOSK-04；英數字、底線、連字號，最多 32 字，未帶或格式錯誤回 422
     * @api-query-field page int optional 頁碼（預設 1）
     * @api-query-field per_page int optional 每頁筆數，-1 代表全部（預設 10）
     * @api-response-field data.items[].id int 預約單ID
     * @api-response-field data.items[].reservation_id string 預約單號
     * @api-response-field data.items[].host_name string 受訪人
     * @api-response-field data.items[].host_company_name string 受訪公司名稱，門牌不存在時為 null
     * @api-response-field data.items[].doorplate_id int 受訪公司（門牌）ID
     * @api-response-field data.items[].floor string 受訪公司樓層，門牌不存在時為 null
     * @api-response-field data.items[].guest_count int 訪客人數
     * @api-response-field data.items[].fast_pass_code string 速通碼
     * @api-response-field data.items[].visitor array 來訪者明細
     * @api-response-field data.items[].visitor[].id int 來訪者ID
     * @api-response-field data.items[].visitor[].guest_name string 來訪者姓名
     * @api-response-field data.items[].visitor[].guest_company_name string 公司名稱，未填為 null
     * @api-response-field data.items[].visitor[].guest_phone string 手機號碼
     */
    public function data(Request $request, GuestApplyService $service)
    {
        $data = $this->validateInput($request, [
            'page' => 'nullable|int|min:1',
            'per_page' => 'nullable|int|min:-1|max:200',
        ]);

        $today = Carbon::today();

        $perPage = (int) ($data['per_page'] ?? 10);

        $result = $this->paginateOrGet(
            $service->applies(
                null,
                $today,
                $today,
                GuestApply::STATUS_NOTIFIED,
            ),
            $perPage === 0 ? 10 : $perPage,
            (int) ($data['page'] ?? 1),
        );

        $result['items'] = collect($result['items'])->map(fn (GuestApply $a) => $this->present($a))->all();

        return $this->success($result);
    }

    /**
     * @api-method POST
     * @api-path /api/factory/guest/create/offline
     * @api-tag Factory
     * @api-summary 離線狀態訪客機新增訪客預約
     * @api-portal *
     * @api-auth app
     * @api-scope guest.apply.createoffline
     * @api-description
     * 請求內容必須帶 `kiosk_id`（訪客機編號，例 `KIOSK-01`），未帶或格式錯誤回 422。
     * 建立一筆現場預約。單號、QR code、速通碼由系統產生，不接受外部傳入；
     * 預約類型固定為 1（現場預約）。現場預約一樣要經受訪公司審核：新增後為 0（待審核），公司審核通過後寄出速通碼通知；
     * 受訪公司設定免審核時直接為 10（已核准）。核准時（含免審核）會依「儀錶板上報設定」上報 `reservation_approved`。
     * - `visit_date`、`visit_start_time`、`visit_end_time`、`guest_count`、`host_name`、`remark`
     * - `is_email_notify`、`is_sms_notify`、`is_auto_remind`、`remind_time`皆為系統寫入
     * @api-request-field kiosk_id string 訪客機編號，必填，例 KIOSK-01～KIOSK-04；英數字、底線、連字號，最多 32 字，未帶或格式錯誤回 422
     * @api-request-field data array 新增預約列表
     * @api-request-field data[].reservation_id string 預約單號
     * @api-request-field data[].fast_pass_code string 速通碼
     * @api-request-field data[].visit_date string 預約日期
     * @api-request-field data[].visit_start_time string 起始時間
     * @api-request-field data[].visit_end_time string 結束時間
     * @api-request-field data[].doorplate_id int 受訪公司（門牌）ID
     * @api-request-field data[].visit_reason int 拜訪事由，必填
     * @api-request-field data[].reservation_status int 審核狀態
     * @api-request-field data[].visitor array 來訪者名單
     * @api-request-field data[].visitor[].name string 來訪者姓名，必填，最長 100 字
     * @api-request-field data[].visitor[].company_name string 公司名稱，必填，最長 150 字
     * @api-request-field data[].visitor[].phone string 手機號碼，必填，數字、加號與連字號，8～30 字元
     * @api-request-field data[].visitor[].email string Email，必填，需為合法格式，最長 150 字
     * @api-request-example {"kiosk_id":"KIOSK-01", "data": [{"reservation_id":"GK2026120100011","doorplate_id":1,"fast_pass_code":1234567890,"visit_date":"2026-12-01","visit_start_time":"11:00","visit_end_time":"12:00","visit_reason":1,"reservation_status":20,"visitor":[{"name":"王小明","company_name":"宏昇工程股份有限公司","phone":"0912-345-678","email":"wang@hseng.com.tw"}]},{"reservation_id":"GK2026120100021","doorplate_id":2,"fast_pass_code":1234509876,"visit_date":"2026-12-01","visit_start_time":"11:00","visit_end_time":"12:00","visit_reason":2,"reservation_status":20,"visitor":[{"name":"陳小明","company_name":"恩德科技股份有限公司","phone":"0978-465-123","email":"chen@hseng.com.tw"}]}]}
     * @api-response-empty
     */
    public function createOffline(Request $request, GuestApplyService $service)
    {
        $data = $this->validateInput($request, [
            'kiosk_id' => ['required', 'string'],
            'data' => ['required', 'array', 'min:1'],
            'data.*.reservation_id' => ['required', 'string'],
            'data.*.doorplate_id' => ['required', 'int', 'exists:site_current.doorplates,id'],
            'data.*.visit_date'   => ['required', 'date'],
            'data.*.visit_start_time' => ['required', 'date_format:H:i'],
            'data.*.visit_end_time' => ['required', 'date_format:H:i', 'after:visit_start_time'],
            'data.*.visit_reason' => ['required', 'int', 'max:100'],
            'data.*.reservation_status' => 'required|int|in:0,1,10,11,20,30,40,50,60,70',
            'data.*.visitor' => ['required', 'array', 'min:1', 'max:10'],
            'data.*.visitor.*.name' => ['required', 'string', 'max:100'],
            'data.*.visitor.*.company_name' => ['required', 'string', 'max:150'],
            'data.*.visitor.*.phone' => ['required', 'string', 'regex:/^[0-9+\-]{8,30}$/'],
            'data.*.visitor.*.email' => ['required', 'email', 'max:150'],
        ]);

        foreach($data['data'] as $item){
            $item['fast_pass_code'] = $item['fast_pass_code'] ?? '';
            $item['guest_count'] = count($item['visitor']);
            $item['host_name'] = '';
            $item['remark'] = '';
            $item['is_email_notify'] = 1;
            $item['is_sms_notify'] = 1;
            $item['is_auto_remind'] = 0;
            $item['remind_time'] = 0;
            $item['reservation_type'] = GuestApply::TYPE_ONSITE;

            $kioskId = $data['kiosk_id'];
            $event_type = GuestKioskReconnect::TYPE_CREATE;
            $event_time = $item['visit_date']." ".$item['visit_start_time'];
            $reservation_id = $item['reservation_id'];

            $service->offline($kioskId, $reservation_id, $event_type, $event_time, $item);
        }

        return $this->success();
    }

    /**
     * @api-method POST
     * @api-path /api/factory/guest/done/offline
     * @api-tag Factory
     * @api-summary 離線期間訪客進場資料
     * @api-portal *
     * @api-auth app
     * @api-scope guest.apply.doneoffline
     * @api-description
     * 請求內容必須帶 `kiosk_id`（訪客機編號，例 `KIOSK-01`），未帶或格式錯誤回 422。
     * 訪客在訪客機報到後，寫入登錄的欄位資訊，並回傳門禁卡號與訪客人數
     * 查無資料（預約單查詢不到，狀態不符、證件櫃使用中）回 404。
     * @api-request-field kiosk_id string 訪客機編號，必填，例 KIOSK-01～KIOSK-04；英數字、底線、連字號，最多 32 字，未帶或格式錯誤回 422
     * @api-request-field data array 進場資料列表
     * @api-request-field data[].reservation_id int 預約單號
     * @api-request-field data[].card_number string 使用卡號
     * @api-request-field data[].slot int 證件櫃ID
     * @api-request-field data[].guest_name string 證件人名稱
     * @api-request-field data[].consent_form int 訪客同意書
     * @api-request-field data[].check_in_at string 報到時間，例: 2026-12-01 11:08:12
     * @api-request-field data[].guest_id_type string 證件類型，選填，規則同 /api/factory/guest/done
     * @api-request-field data[].guest_id_number string 證件號碼，選填，規則同 /api/factory/guest/done
     * @api-request-field data[].passport_number string 護照號碼，guest_id_type 為 passport 時必填，規則同 /api/factory/guest/done
     * @api-request-field data[].guest_id_image string 身分證影像 base64，選填，規則同 /api/factory/guest/done；收到後立即加密存檔，離線佇列不保留明文
     * @api-request-example {"kiosk_id":"KIOSK-01","data":[{"reservation_id": "GA202612010001","card_number":"1234588888","slot": 2, "consent_form": 1,"check_in_at":"2026-12-01 11:08:12", "guest_name": "王大明", "guest_id_type": "twid", "guest_id_number": "F123456789", "guest_id_image": "/9j/4AAQSkZJRgABAQEAYABgAAD" },{"reservation_id": "GK2026120100011","card_number":"1234588889", "slot": 3, "consent_form": 1,"check_in_at":"2026-12-01 11:08:12", "guest_name": "李小華", "guest_id_type": "passport", "passport_number": "330012345", "guest_id_image": "/9j/4AAQSkZJRgABAQEAYABgAAD"}]}
     * @api-response-field data.id int 預約單ID
     * @api-response-field data.reservation_id string 預約單號
     * @api-response-field data.guest_count int 訪客人數
     * @api-response-field data.access_card_no string 門禁卡號
     */
    public function doneOffline(Request $request, GuestApplyService $service, GuestIdService $ids)
    {
        $data = $this->validateInput($request, [
            'kiosk_id' => 'required|string',
            'data.*.reservation_id' => 'required|string',
            'data.*.card_number' => 'required|string',
            'data.*.slot' => 'required|int',
            'data.*.guest_name' => 'required|string|max:100',
            'data.*.consent_form' => 'required|int|max:1',
            'data.*.check_in_at' => 'required|date_format:Y-m-d H:i:s',
            'data.*.guest_id_type' => 'nullable|string|max:20',
            'data.*.guest_id_number' => 'nullable|string|max:20',
            'data.*.passport_number' => 'nullable|string|max:30',
            'data.*.guest_id_image' => 'nullable|string|max:'.GuestIdService::maxBase64Length(),
        ]);

        try {
            foreach($data['data'] as $item){
                // 離線佇列（guest_kiosk_reconnect.json_file）不可留身分證明文：這裡就加密，佇列只存密文與加密檔路徑
                $idDoc = $ids->prepare(
                    $item['guest_name'],
                    $item['guest_id_type'] ?? null,
                    $item['guest_id_number'] ?? null,
                    $item['passport_number'] ?? null,
                    $item['guest_id_image'] ?? null,
                    $data['kiosk_id'],
                );
                unset($item['guest_id_type'], $item['guest_id_number'], $item['passport_number'], $item['guest_id_image']);
                if ($idDoc !== null) {
                    $item['id_doc'] = $idDoc;
                }

                $kioskId = $data['kiosk_id'];
                $event_type = GuestKioskReconnect::TYPE_CHECK_IN;
                $event_time = $item['check_in_at'];
                $reservation_id = $item['reservation_id'];

                $service->offline($kioskId, $reservation_id, $event_type, $event_time, $item);
            }

        } catch (RuntimeException $e) {
            return $this->failFromService($e);
        }

        return $this->success();
    }

    /**
     * @api-method GET
     * @api-path /api/factory/guest/slot
     * @api-tag Factory
     * @api-summary 證件櫃列表
     * @api-portal *
     * @api-auth app
     * @api-scope guest.apply.slot
     * @api-description
     * query string 必須帶 `kiosk_id`（訪客機編號，例 `KIOSK-01`），未帶或格式錯誤回 422。
     * 取得全部證件櫃及其目前狀態，供現場訪客機顯示可選擇的證件櫃。
     * 狀態以呼叫當下為準；實際報到時系統仍會再次檢查，已被占用的證件櫃會回傳 HTTP 404。
     * 查詢參數（query string）：`status`（選填，使用狀態），例如 `GET /api/factory/guest/slot?kiosk_id=KIOSK-01&status=1`。
     * @api-dict guest_slot_status 0=空閒,1=使用中
     * @api-query-field kiosk_id string 訪客機編號，必填，例 KIOSK-01～KIOSK-04；英數字、底線、連字號，最多 32 字，未帶或格式錯誤回 422
     * @api-query-field page int optional 頁碼（預設 1）
     * @api-query-field per_page int optional 每頁筆數，-1 代表全部，未傳則使用配置值
     * @api-query-field status int optional 使用狀態，0為未使用，1為使用中，未傳則回傳全部
     * @api-response-field data[].id int 證件櫃ID
     * @api-response-field data[].name string 證件櫃名稱
     * @api-response-field data[].status int dict:guest_slot_status 證件櫃狀態
     */
    public function slot(Request $request, GuestSlotService $slot)
    {
        $data = $this->validateInput($request, [
            'slot' => 'nullable|int|in:0,1',
            'page' => 'nullable|int|min:1',
            'per_page' => 'nullable|int|min:-1|max:200',
        ]);

        $perPage = (int) ($data['per_page'] ?? -1);

        $result = $this->paginateOrGet(
            $slot->slots($data['slot'] ?? null),
            $perPage === 0 ? 10 : $perPage,
            (int) ($data['page'] ?? 1),
        );

        $result['items'] = collect($result['items'])->map(fn (GuestSlot $g) => $this->presentSlot($g))->all();

        return $this->success($result);
    }

    private function present(GuestApply $apply): array
    {
        return [
            'id' => $apply->id,
            'reservation_id' => $apply->reservation_id,
            'host_name' => $apply->host_name,
            'host_company_name' => $apply->doorplate?->company_name,
            'doorplate_id' => $apply->doorplate_id,
            'floor' => $apply->doorplate?->floor !== null ? (string) $apply->doorplate->floor : null,
            'guest_count' => $apply->guest_count,
            'fast_pass_code' => $apply->fast_pass_code,
            'visitor' => $apply->guests->map(fn (Guest $g) => [
                'id' => $g->id,
                'guest_name' => $g->name,
                'guest_company_name' => $g->company_name,
                'guest_phone' => $g->phone,
            ])->all(),
        ];
    }

    /** 訪客機完成報到 */
    private function presentDone(GuestApply $apply): array
    {
        return [
            'id' => $apply->id,
            'reservation_id' => $apply->reservation_id,
            'guest_count' => $apply->guest_count,
            'access_card_no' => $apply->access_card_no
        ];
    }

    private function presentSlot(GuestSlot $guestSlot): array
    {
        return [
            'id' => $guestSlot->id,
            'name' => $guestSlot->name,
            'status' => $guestSlot->status,
        ];
    }

    private function presentCard(AccessCard $card): array
    {
        return [
            'id' => $card->id,
            'card_number' => $card->card_number,
            'person_id' => $card->person_id,
        ];
    }
}
