<?php


namespace App\Api\Guest\Services;

use Carbon\Carbon;

use App\Api\Guest\Models\Guest;
use App\Api\Guest\Models\GuestApply;
use App\Api\Guest\Models\GuestSlot;
use App\Api\DataSetting\Models\Doorplate;
use App\Api\Guest\Models\GuestCompanyMember;
use App\Api\Guest\Models\GuestKioskReconnect;
use App\Api\SystemConfig\Models\SystemConfig;

use App\Api\Access\Models\AccessCard;
use App\Api\Access\Models\AccessCardLog;
use App\Api\Access\Services\AccessService;
use App\Support\Dashboard\DashboardReporter;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use chillerlan\QRCode\Output\QROutputInterface;
use RuntimeException;
class GuestApplyService
{
    public function __construct(private readonly AccessService $accessService) {}
    /** 可以修改／取消的狀態：待審核、核准 */
    private const EDITABLE_STATUSES = [
        GuestApply::STATUS_PENDING,
        GuestApply::STATUS_EDIT_PENDING,
        GuestApply::STATUS_APPROVED,
        GuestApply::STATUS_EDIT_APPROVED,
    ];

    /** 取消、拒絕的狀態，將QRcode改為null */
    private const QRCODENULL_STATUSES = [
        GuestApply::STATUS_CANCELLED,
        GuestApply::STATUS_REJECTED,
    ];

    private const CANCELLABLE_STATUSES = self::EDITABLE_STATUSES;

    /**
     * 預約單查詢條件（不分頁，分頁由 Controller 的 paginateOrGet 處理）。
     */
    public function applies(?string $keyword = null, ?string $date_from = null, ?string $date_to = null, ?int $status = null): Builder
    {
        $query = GuestApply::query()->with(['guests', 'doorplate:id,company_name,floor'])
            ->orderByDesc('visit_date')->orderByDesc('visit_start_time')->orderByDesc('id');

        if (! empty($keyword)) {
            $kw = '%'.$keyword.'%';
            $query->where(function ($q) use ($kw) {
                $q->where('reservation_id', 'like', $kw)
                    ->orWhere('host_name', 'like', $kw)
                    ->orWhereHas('guests', fn ($g) => $g->where('name', 'like', $kw));
            });
        }
        if (! empty($date_from)) {
            $query->whereDate('visit_date', '>=', $date_from);
        }
        if (! empty($date_to)) {
            $query->whereDate('visit_date', '<=', $date_to);
        }
        if (isset($status) && $status !== '') {
            $query->where('reservation_status', (int) $status);
        }

        return $query;
    }

    /**
     * 事前預約建立後的審核狀態。
     * - 公司員工從公司端口建立（$byCompanyEmployee=true）：依所屬公司（門牌）的審核開關，
     *   需要審核 → 0 待審核；免審核 → 10 已核准（自動通過）。
     * - 其他來源（訪客申請、後台建立）：一律 0 待審核，不受公司開關影響，
     *   由受訪公司的公司管理員／審核者（或後台）審核。
     */
    public function initialStatus(int $doorplate_id, bool $byCompanyEmployee): int
    {
        if ($byCompanyEmployee && ! $this->approvalRequired($doorplate_id)) {
            return GuestApply::STATUS_APPROVED;
        }

        return GuestApply::STATUS_PENDING;
    }

    /**
     * 現場預約（訪客機建立）的初始狀態：一樣要經受訪公司審核（待審核 0）；
     * 公司設定免審核時直接已核准（10）。審核通過時才上報儀錶板 reservation_approved。
     */
    public function walkInStatus(int $doorplate_id): int
    {
        return $this->approvalRequired($doorplate_id) ? GuestApply::STATUS_PENDING : GuestApply::STATUS_APPROVED;
    }

    public function create(int $doorplate_id, string $date, string $start_time, string $end_time, int $visitor_count, string $host_name, int $purpose, string $notes, bool $email_notify, bool $sms_notify, bool $reminder_enabled, int $reminder_time, array $visitors, int $reservation_type, int $reservation_status, ?int $created_by = null): GuestApply
    {
        $this->assertTimeRange($start_time, $end_time);
        $this->assertVisitorCount((int) $visitor_count, $visitors);

        $apply = DB::connection('site_current')->transaction(function () use ( $doorplate_id, $date, $start_time, $end_time,  $visitor_count, $host_name,  $purpose, $notes, $email_notify, $sms_notify, $reminder_enabled, $reminder_time, $visitors, $reservation_type, $reservation_status, $created_by) {
            $apply = GuestApply::query()->create([
                'doorplate_id' => $doorplate_id,
                'visit_date' => $date,
                'visit_start_time' => $start_time,
                'visit_end_time' => $end_time,
                'guest_count' => $visitor_count,
                'host_name' => $host_name,
                'visit_reason' => $purpose,
                'remark' => $notes ?? '',
                'is_email_notify' => (bool) ($email_notify ?? false),
                'is_sms_notify' => (bool) ($sms_notify ?? false),
                'is_auto_remind' => (bool) ($reminder_enabled ?? false),
                // 沒開啟提醒時不保留分鐘數，避免殘留舊值
                'remind_time' => ! empty($reminder_enabled) ? ($reminder_time ?? 0) : 0,
                'reservation_id' => $this->nextAppliesNo(),
                'qr_code' => $this->uniqueCode('qr_code', fn () => Str::random(40)),
                'fast_pass_code' => $this->uniqueCode('fast_pass_code', fn () => (string) random_int(1000000000, 9999999999)),
                'reservation_type' => $reservation_type,
                'reservation_status' => $reservation_status,
                'consent_form' => 0,
                'created_by' => $created_by,
            ]);

            foreach ($visitors as $v) {
                Guest::query()->create([
                    'guest_applies_id' => $apply->id,
                    'name' => $v['name'],
                    'company_name' => $v['company_name'] ?? null,
                    'title' => $v['title'] ?? null,
                    'phone' => $v['phone'],
                    'email' => $v['email'] ?? null,
                    'plate_number' => $v['plate_number'] ?? null,
                ]);
            }

            return $apply;
        });

        if($email_notify){
            $guest_first_name = $visitors[0]['name'];
            $content = "您在" . $date . ' '.$start_time. '-'.$end_time.'有一件新的預約，來訪者:'. $guest_first_name. '('.$visitor_count.'人)';
            $this->sendEmailToCompany($apply->id, "【訪客系統】預約通知", $content);
        }

        // 建立當下就是已核准（公司設定免審核）：跟人工審核通過一樣上報儀錶板，事前預約與現場預約都一樣。
        if ($reservation_status === GuestApply::STATUS_APPROVED) {
            DashboardReporter::approved($apply);
        }

        return $apply;
    }

    /**
     * 查看預約單：查看單筆預約單資料
     */
    public function show(int $id){

        // 'doorplate:id,company_name,floor' 只取需要的欄位；id 一定要選，否則關聯對不起來
        $apply = GuestApply::query()
            ->with(['guests', 'doorplate:id,company_name,floor'])
            ->find($id);

        if (! $apply) {
            throw new RuntimeException(__('api.guest_apply.not_found'), 404);
        }

        return $apply;
    }

    /**
     * 修改預約單：整批覆寫來訪者明細；不重新產生單號與驗證碼。
     */
    public function update(int $id, int $doorplate_id, string $date, string $start_time, string $end_time, int $visitor_count, string $host_name, int $purpose, string $notes, bool $email_notify, bool $sms_notify, bool $reminder_enabled, int $reminder_time, array $visitors, bool $byCompanyEmployee = false): GuestApply
    {
        $this->assertTimeRange($start_time, $end_time);
        $this->assertVisitorCount((int) $visitor_count , $visitors);

        $apply = GuestApply::query()->find($id);
        if (! $apply) {
            throw new RuntimeException(__('api.guest_apply.not_found'));
        }
        $this->assertMutable($apply, self::CANCELLABLE_STATUSES);

        // 修改後要不要重新審核：只有公司員工從公司端口修改、且公司設定免審核時才直接「修改已核准」；
        // 其他來源的修改一律回到「修改待審核」（同 initialStatus 的規則）。
        $autoApproved = $byCompanyEmployee && ! $this->approvalRequired($doorplate_id);

        $apply = DB::connection('site_current')->transaction(function () use ($apply, $doorplate_id, $date, $start_time, $end_time, $visitor_count, $host_name, $purpose, $notes,  $email_notify, $sms_notify, $reminder_enabled, $reminder_time, $visitors, $autoApproved) {
            $apply->update([
                'doorplate_id' => $doorplate_id,
                'visit_date' => $date,
                'visit_start_time' => $start_time,
                'visit_end_time' => $end_time,
                'guest_count' => $visitor_count,
                'host_name' => $host_name,
                'visit_reason' => $purpose,
                'remark' => $notes ?? null,
                'is_email_notify' => (bool) ($email_notify ?? false),
                'is_sms_notify' => (bool) ($sms_notify ?? false),
                'is_auto_remind' => (bool) ($reminder_enabled ?? false),
                // 沒開啟提醒時不保留分鐘數，避免殘留舊值
                'remind_time' => ! empty($reminder_enabled) ? ($reminder_time ?? null) : null,
                'reservation_status' => $autoApproved ? GuestApply::STATUS_EDIT_APPROVED : GuestApply::STATUS_EDIT_PENDING,
            ]);

            Guest::query()->where('guest_applies_id', $apply->id)->delete();

            foreach ($visitors as $v) {
                Guest::query()->create([
                    'guest_applies_id' => $apply->id,
                    'name' => $v['name'],
                    'company_name' => $v['company_name'] ?? null,
                    'title' => $v['title'] ?? null,
                    'phone' => $v['phone'],
                    'email' => $v['email'] ?? null,
                    'plate_number' => $v['plate_number'] ?? null,
                ]);
            }

            return $apply;
        });

        // 免審核自動「修改已核准」：跟人工審核通過修改一樣上報儀錶板。
        if ($autoApproved) {
            DashboardReporter::modified($apply);
        }

        return $apply;
    }

    /**
     * 公司端口審核前檢查：只有待審核（0）／修改待審核（1）的預約單可以核准或拒絕。
     * （公司範圍由 GuestApply 全域範圍處理，別家公司的單在這裡就會是找不到。）
     */
    public function assertPendingApproval(int $id): void
    {
        $apply = GuestApply::query()->find($id);
        if (! $apply) {
            throw new RuntimeException(__('api.guest_apply.not_found'), 404);
        }

        if (! in_array($apply->reservation_status, [GuestApply::STATUS_PENDING, GuestApply::STATUS_EDIT_PENDING], true)) {
            throw new RuntimeException(__('api.guest_apply.not_pending'));
        }
    }

    /** 受訪公司（門牌）是否需要審核；門牌找不到（含已刪除）時保守視為需要審核 */
    private function approvalRequired(int $doorplate_id): bool
    {
        $required = Doorplate::query()->withTrashed()->whereKey($doorplate_id)->value('approval_required');

        return $required === null ? true : (bool) $required;
    }

    public function delete(int $id): void
    {
        $apply = GuestApply::query()->find($id);
        if (! $apply) {
            throw new RuntimeException(__('api.guest_apply.not_found'));
        }

        $apply->delete();
    }

    /**
     * 取消預約單：reservation_status 設為 60，並清除 QR code 與速通碼、門禁卡號讓它們立刻失效。
     * 資料保留不刪除（取消不是刪除）。
     */
    public function cancel(int $id): GuestApply
    {
        $apply = GuestApply::query()->find($id);
        if (! $apply) {
            throw new RuntimeException(__('api.guest_apply.not_found'));
        }

        $this->assertMutable($apply, self::EDITABLE_STATUSES);

        $apply->update([
            'reservation_status' => GuestApply::STATUS_CANCELLED,
            'qr_code' => null,
            'fast_pass_code' => null,
            'access_card_no' => null,
            'complete_dtatus' => GuestApply::COMPLETED,
        ]);

        DashboardReporter::cancelled($apply);   // 上報儀錶板：取消

        return $apply;
    }

    /**
     * 修改預約單狀態
     */
    public function status(int $id, int $status)
    {
        $apply = GuestApply::query()->find($id);
        if(!$apply) {
            throw new RuntimeException(__('api.guest_apply.not_found'));
        }

        // 依據原先審核狀態修改核准狀態
        $reservation_status = $apply->reservation_status;
        if($reservation_status == 0 && $status == 1) {
            $status = 10;
        } elseif($reservation_status == 1 && $status == 1) {
            $status = 11;
        }

        $updateData = [
            'reservation_status' => $status,
        ];

        if (in_array($status, self::QRCODENULL_STATUSES, true)) {
            $updateData['qr_code'] = null;
            $updateData['fast_pass_code'] = null;
            $updateData['access_card_no'] = null;
            $updateData['complete_status'] = GuestApply::COMPLETED;
        }

        // 後台手動改成已到／已離場：補上報到、離場時間（儀錶板通知要帶 check_in_at／check_out_at），已有值不覆蓋
        $statusChanged = (int) $reservation_status !== $status;
        if ($statusChanged && $status === GuestApply::STATUS_CHECKED_IN && ! $apply->check_in_at) {
            $updateData['check_in_at'] = now();
        }
        if ($statusChanged && $status === GuestApply::STATUS_CHECKED_OUT) {
            if (! $apply->check_in_at) {
                $updateData['check_in_at'] = now();
            }
            if (! $apply->check_out_at) {
                $updateData['check_out_at'] = now();
            }
        }

        $apply->update($updateData);

        // 上報儀錶板：狀態沒變（重複送出同一個狀態）不重複上報
        if ($statusChanged) {
            match ($status) {
                GuestApply::STATUS_APPROVED => DashboardReporter::approved($apply),
                GuestApply::STATUS_EDIT_APPROVED => DashboardReporter::modified($apply),
                GuestApply::STATUS_CHECKED_IN => DashboardReporter::checkin($apply),
                GuestApply::STATUS_CHECKED_OUT => DashboardReporter::checkout($apply),
                GuestApply::STATUS_CANCELLED => DashboardReporter::cancelled($apply),
                default => null,   // 20 已通知、30 未到、70 已拒絕：規格書沒有對應通知
            };
        }

        return $apply;
    }

    /**
     * 以速通碼查詢「今天、已通知」的預約單。
     */
    public function check(string $check_value)
    {
        $apply = GuestApply::query()
            ->with(['guests', 'doorplate:id,company_name,floor'])
            ->where('reservation_status', GuestApply::STATUS_NOTIFIED)
            ->where('visit_date', today()->toDateString())
            ->orderBy('visit_start_time')
            ->where('fast_pass_code', trim($check_value))
            ->first();

        if (! $apply) {
            throw new RuntimeException(__('api.guest_apply.not_found'), 404);
        }

        return $apply;
    }

    /**
     * 訪客報到後資料寫入與回傳
     */
    public function checkDone(int $id, int $slot, int $consentForm, string $guest_name, ?array $idDoc = null)
    {
        $apply = DB::connection('site_current')->transaction(function () use ($id, $slot, $consentForm, $guest_name, $idDoc) {
            // 先鎖預約單，避免同一筆被同時報到兩次
            $apply = GuestApply::query()->lockForUpdate()->find($id);
            if (! $apply) {
                throw new RuntimeException(__('api.guest_apply.not_found'), 404);
            }
            if ($apply->reservation_status !== GuestApply::STATUS_NOTIFIED) {
                throw new RuntimeException(__('api.guest_apply.not_checkable'), 404);
            }

            // 再鎖證件櫃，不存在與已占用分開處理
            $cardSlot = GuestSlot::query()->lockForUpdate()->find($slot);
            if (! $cardSlot) {
                throw new RuntimeException(__('api.guest_slot.not_found'), 404);
            }
            if ((int) $cardSlot->status !== GuestSlot::STATUS_FREE) {
                throw new RuntimeException(__('api.guest_slot.in_use'), 404);
            }

            $doorplate = Doorplate::query()->find($apply->doorplate_id);
            $card = AccessCard::query()->where('status', AccessCard::STATUS_FREE)
                                    ->where(function ($q) {
                                        // 排除純數字 person_id 的特殊卡（樓層卡等）
                                        $q->whereNull('person_id')->orWhereRaw('person_id NOT REGEXP ?', ['^[0-9]+$']);
                                    })
                                    ->inRandomOrder()      // ORDER BY RAND(
                                    ->lock('FOR UPDATE SKIP LOCKED')   // 取代 lockForUpdate()->skipLocked()
                                    ->first();

            if(!$card){
                throw new RuntimeException(__('api.access.not_card_empty'), 404);
            }

            // 將訪客卡資訊傳到門禁
            $visit_start_time = date('H:i', strtotime($apply->visit_start_time));
            $visit_end_time = date('H:i', strtotime($apply->visit_end_time));
            $this->accessService->AddAccess($card->card_number, $doorplate->floor, $card->id, $card->person_id, $visit_start_time, $visit_end_time);

            // 更新證件櫃
            $cardSlot->update([
                'reservation_id' => $apply->reservation_id,
                'status' => GuestSlot::STATUS_USED,
            ]);

            $apply->loadMissing('guests');
            $guest_check = 2;
            foreach ($apply->guests as $guest) {
                if ($guest->name === trim($guest_name)) {
                    $guest_check = 1;
                    break;
                }
            }

            // 更新訪客預約單
            $apply->update([
                'id_card_slot_no' => $cardSlot->name,
                'consent_form' => $consentForm,
                'reservation_status' => GuestApply::STATUS_CHECKED_IN,
                'check_in_at' => now(),
                'access_card_no' => $card->card_number,
                'check_guest_name' => $guest_check
            ]);

            // 身分證資料（已加密、脫敏；總開關關閉時 $idDoc 為 null）與報到同一個交易寫入
            if ($idDoc !== null) {
                app(GuestIdService::class)->persist($apply->id, $idDoc);
            }

            $card = AccessCard::query()->where('card_number', $card->card_number)->first();
            $card->update([
                'guest_applies_id' => $apply->id,
                'reservation_id' => $apply->reservation_id,
            ]);

            AccessCardLog::query()->create([
                'card_number' => $card->card_number,
                'guest_applies_id' => $apply->id,
                'remark' => '進場'
            ]);

            $guest_first = $apply->guests->first();
            $name        = $guest_first?->name;
            $guest_count = $apply->guest_count;

            $this->sendEmailToCompany($apply->id, "【訪客系統】訪客進場通知", '您的訪客 '.$name.'('.$guest_count.'人)已抵達。');

            return $apply;
        });

        DashboardReporter::checkin($apply);   // 上報儀錶板：報到（交易已提交）

        return $apply;
    }

    public function leave(int $card_no){

        $apply = DB::connection('site_current')->transaction(function () use ($card_no) {
            // 卡池尋找使用的預約單ID
            $card = AccessCard::query()->where('card_number', $card_no)->first();

            $apply = GuestApply::query()->find($card->guest_applies_id);

            if (! $apply) {
                throw new RuntimeException(__('api.guest_apply.not_found'), 404);
            }

            $cardSlot = GuestSlot::query()->where('name', $apply->id_card_slot_no)->first();

            if (!$cardSlot) {
                throw new RuntimeException(__('api.guest_slot.not_found'), 404);
            }

            // 將移除訪客卡資訊傳到門禁
            $this->accessService->DeleteAccess($card_no);

            // 更新證件櫃資訊
            $cardSlot->update([
                'reservation_id' => null,
                'status' => GuestSlot::STATUS_FREE,
            ]);

            $apply->update([
                'id_card_slot_no' => null,
                'fast_pass_code' => null,
                'reservation_status' => GuestApply::STATUS_CHECKED_OUT,
                'check_out_at' => now(),
                'complete_status' => GuestApply::COMPLETED,
            ]);

            AccessCardLog::query()->create([
                'card_number' => $card_no,
                'guest_applies_id' => $apply->id,
                'remark' => '離場'
            ]);

            return $apply;
        });

        DashboardReporter::checkout($apply);   // 上報儀錶板：離場（交易已提交）

        return $apply;
    }

    public function leaveButton(int $id){
        $apply = DB::connection('site_current')->transaction(function () use ($id) {

            $apply = GuestApply::query()->find($id);
            if (! $apply) {
                throw new RuntimeException(__('api.guest_apply.not_found'), 404);
            }

            $card_number = $apply->access_card_no;
            // 如有進場狀態，檢查證件櫃、移除訪客卡權限
            if($apply->check_in_at){
                $cardSlot = GuestSlot::query()->where('name', $apply->id_card_slot_no)->first();
                if (!$cardSlot) {
                    throw new RuntimeException(__('api.guest_slot.not_found'), 404);
                }

                // 將移除訪客卡資訊傳到門禁
                $this->accessService->DeleteAccess($card_number);

                // 更新證件櫃資訊
                $cardSlot->update([
                    'reservation_id' => null,
                    'status' => GuestSlot::STATUS_FREE,
                ]);
            }else{
                $card_number = "例外離場(暫無訪客卡紀錄)";
            }

            $update = [
                'id_card_slot_no' => null,
                'fast_pass_code' => null,
                'reservation_status' => GuestApply::STATUS_CHECKED_OUT,
                'check_out_at' => now(),
            ];

            // 檢查預約單是否已結案: 檢查是否有進場紀錄
            if($apply->check_in_at){
                $update['complete_status'] = GuestApply::COMPLETED;
            }

            $apply->update($update);

            AccessCardLog::query()->create([
                'card_number' => $card_number,
                'guest_applies_id' => $apply->id,
                'remark' => '離場'
            ]);

            return $apply;
        });

        DashboardReporter::checkout($apply);   // 上報儀錶板：離場（交易已提交）

        return $apply;
    }

    /**
     * 訪客機拿取特殊門禁卡
     */
    public function spCard(string $name): Builder
    {
        if ($name === 'access_sp') {
            // 純數字的 person_id（樓層卡等特殊訪客卡）；空值與有文字的都排除
            return AccessCard::query()->whereRaw('person_id REGEXP ?', ['^[0-9]+$']);
        }

        // 逸出 % 與 _，避免輸入的字被當成萬用字元
        $keyword = addcslashes($name, '%_\\');

        return AccessCard::query()->where('person_id', 'like', $keyword.'%');
    }

    /**
     * 訪客機離線後資料紀錄
     */
    public function offline(string $kioskId, string $reservation_id, int $event_type, string  $event_time, array $item)
    {
        $apply = GuestKioskReconnect::query()->create([
            'kiosk_id' => $kioskId,
            'reservation_id' => $reservation_id,
            'event_type' => $event_type,
            'event_time' => $event_time,
            'json_file' => is_array($item) ? json_encode($item, JSON_UNESCAPED_UNICODE) : $item,
        ]);

        return $apply;
    }

    /**
     * 離線資料寫入作業
     */
    public function offlineDataInsert()
    {
        // 抓取未更新資料，並且按事件狀態排列處理順序，新增 > 入場 > 離場。
        $items = GuestKioskReconnect::query()
            ->where('status', GuestKioskReconnect::STATUS_WAIT)
            ->whereIn('event_type', [GuestKioskReconnect::TYPE_CREATE, GuestKioskReconnect::TYPE_CHECK_IN]) // 離場(2)尚未實作，先不撈
            ->orderBy('event_time') // 依事件時間排序
            ->orderBy('id')
            ->get();
        $allUpdate = true;

        foreach($items as $item){
            try {
                $p = json_decode((string) $item->json_file, true);
                if (! is_array($p)) {
                    throw new RuntimeException('invalid json_file');
                }

                if ((int) $item->event_type === GuestKioskReconnect::TYPE_CREATE) {
                    $this->createoffline(
                        (string) $p['reservation_id'],
                        (int) $p['doorplate_id'],
                        (string) ($p['fast_pass_code'] ?? ''),
                        (string) $p['visit_date'],
                        (string) $p['visit_start_time'],
                        (string) $p['visit_end_time'],
                        (int) $p['guest_count'],
                        (string) ($p['host_name'] ?? ''),
                        (int) ($p['visit_reason'] ?? 0),
                        (string) ($p['remark'] ?? ''),
                        (bool) ($p['is_email_notify'] ?? false),
                        (bool) ($p['is_sms_notify'] ?? false),
                        (bool) ($p['is_auto_remind'] ?? false),
                        (int) ($p['remind_time'] ?? 0),
                        (array) ($p['visitor'] ?? []),
                        (int) ($p['reservation_type'] ?? 0),
                        (int) $p['reservation_status'],
                    );
                } else if ((int) $item->event_type === GuestKioskReconnect::TYPE_CHECK_IN) {
                    $this->checkDoneOffline(
                        (string) $p['reservation_id'],
                        (string) $p['card_number'],
                        (int) $p['slot'],
                        (int) ($p['consent_form'] ?? 0),
                        (string) ($p['guest_name'] ?? ''),
                        (string) $p['check_in_at'],
                        is_array($p['id_doc'] ?? null) ? $p['id_doc'] : null,
                    );
                }

                $item->update(['status' => GuestKioskReconnect::STATUS_UPDATE]);
            } catch (\Throwable $th) {
                $item->update(['status' => GuestKioskReconnect::STATUS_FAILED]);
                $allUpdate = false;

                Log::warning('離線資料寫入失敗', [
                    'id' => $item->id,
                    'reservation_id' => $item->reservation_id,
                    'event_type' => $item->event_type,
                    'error' => get_class($th),
                    'code' => $th->getCode(),
                ]);
            }
        }

        // 離線資料寫入作業完成後檢查是否有預約單只有離場資料
        GuestApply::query()
            ->where('reservation_status', GuestApply::STATUS_CHECKED_OUT)
            ->whereNull('check_in_at')
            ->whereNotNull('check_out_at')
            ->pluck('reservation_id')
            ->each(fn ($id) => Log::warning("錯誤資料，預約單號: {$id} 無入場資料。"));

        return $allUpdate;
    }

    /**
     * 訪客機離線期間新增預約單
     */
    public function createoffline(string $reservation_id,int $doorplate_id, string $fast_pass_code, string $date, string $start_time, string $end_time, int $visitor_count, string $host_name, int $purpose, string $notes, bool $email_notify, bool $sms_notify, bool $reminder_enabled, int $reminder_time, array $visitors, int $reservation_type, int $reservation_status, ?int $created_by = null): void
    {
        $existing = GuestApply::withTrashed()->where('reservation_id', $reservation_id)->first();
        if ($existing) {
            return;
        }

        $this->assertTimeRange($start_time, $end_time);
        $this->assertVisitorCount((int) $visitor_count, $visitors);

        if(empty($fast_pass_code)){
            $fast_pass_code = $this->uniqueCode('fast_pass_code', fn () => (string) random_int(1000000000, 9999999999));
        }

        $apply = DB::connection('site_current')->transaction(function () use ($reservation_id, $doorplate_id, $date, $start_time, $end_time, $visitor_count, $host_name, $purpose, $notes, $email_notify, $sms_notify, $reminder_enabled, $reminder_time, $fast_pass_code, $reservation_type, $reservation_status, $created_by, $visitors) {
            $apply = GuestApply::query()->create([
                'reservation_id' => $reservation_id,
                'doorplate_id' => $doorplate_id,
                'visit_date' => $date,
                'visit_start_time' => $start_time,
                'visit_end_time' => $end_time,
                'guest_count' => $visitor_count,
                'host_name' => $host_name,
                'visit_reason' => $purpose,
                'remark' => $notes ?? '',
                'is_email_notify' => (bool) ($email_notify ?? false),
                'is_sms_notify' => (bool) ($sms_notify ?? false),
                'is_auto_remind' => (bool) ($reminder_enabled ?? false),
                // 沒開啟提醒時不保留分鐘數，避免殘留舊值
                'remind_time' => ! empty($reminder_enabled) ? ($reminder_time ?? 0) : 0,
                'qr_code' => $this->uniqueCode('qr_code', fn () => Str::random(40)),
                'fast_pass_code' => $fast_pass_code,
                'reservation_type' => $reservation_type,
                'reservation_status' => $reservation_status,
                'consent_form' => 0,
                'created_by' => $created_by,
            ]);

            foreach ($visitors as $v) {
                Guest::query()->create([
                    'guest_applies_id' => $apply->id,
                    'name' => $v['name'],
                    'company_name' => $v['company_name'] ?? null,
                    'title' => $v['title'] ?? null,
                    'phone' => $v['phone'],
                    'email' => $v['email'] ?? null,
                    'plate_number' => $v['plate_number'] ?? null,
                ]);
            }

            return $apply;
        });


        try {
            if($email_notify){
                $guest_first_name = $visitors[0]['name'];
                $content = "您在" . $date . ' '.$start_time. '-'.$end_time.'有一件新的預約，來訪者:'. $guest_first_name. '('.$visitor_count.'人)';
                $this->sendEmailToCompany($apply->id, "【訪客系統】預約通知", $content);
            }

            // 建立當下就是已核准（公司設定免審核）：跟人工審核通過一樣上報儀錶板，事前預約與現場預約都一樣。
            if ($reservation_status === GuestApply::STATUS_APPROVED) {
                DashboardReporter::approved($apply);
            }

        } catch (\Throwable $th) {
            Log::warning('離線新增預約通知／上報失敗', [
                'reservation_id' => $reservation_id,
                'error' => get_class($th),
            ]);
        }
    }

    /**
     * 訪客報到後資料寫入與回傳
     */
    public function checkDoneOffline(string $reservation_id, string $card_number, int $slot, int $consentForm, string $guest_name, string $check_in_at, ?array $idDoc = null): void
    {
        $alreadyCheckedIn = false;

        $apply = DB::connection('site_current')->transaction(function () use ($reservation_id, $slot, $consentForm, $guest_name, $check_in_at, $card_number, $idDoc, &$alreadyCheckedIn) {
            // 先鎖預約單，避免同一筆被同時報到兩次
            $apply = GuestApply::query()->lockForUpdate()->where("reservation_id", $reservation_id)->first();

            if (! $apply) {
                throw new RuntimeException(__('api.guest_apply.not_found'), 404);
            }
            if ($apply->check_in_at) {
                $alreadyCheckedIn = true;
                return $apply; // 已經入場過，重跑視為成功
            }

            // 已取消、尚未核准的單不能入場；其餘（核准、已通知、未到、已離場）都接受
            if (in_array($apply->reservation_status, [
                GuestApply::STATUS_CANCELLED,
                GuestApply::STATUS_PENDING,
                GuestApply::STATUS_EDIT_PENDING,
            ], true)) {
                throw new RuntimeException(__('api.guest_apply.not_checkable'), 404);
            }

            $cardSlot = GuestSlot::query()->lockForUpdate()->find($slot);
            if (! $cardSlot) {
                throw new RuntimeException(__('api.guest_slot.not_found'), 404);
            }

            // 如尚未離場，更新證件櫃
            if(!$apply->check_out_at){
                $cardSlot->update([
                    'reservation_id' => $apply->reservation_id,
                    'status' => GuestSlot::STATUS_USED,
                ]);
            }

            $apply->loadMissing('guests');
            $guest_check = 2;
            foreach ($apply->guests as $guest) {
                if (trim($guest->name) === trim($guest_name)) {
                    $guest_check = 1;
                    break;
                }
            }

            // 如果是已經離場的，不改變預約單狀態
            $reservation_status = GuestApply::STATUS_CHECKED_IN;
            if($apply->reservation_status == GuestApply::STATUS_CHECKED_OUT ){
                $reservation_status = GuestApply::STATUS_CHECKED_OUT;
            }

            // 更新訪客預約單
            $apply->update([
                'id_card_slot_no' => $cardSlot->name,
                'consent_form' => $consentForm,
                'reservation_status' => $reservation_status,
                'check_in_at' => $check_in_at,
                'access_card_no' => $card_number,
                'check_guest_name' => $guest_check
            ]);

            if ($idDoc !== null) {
                app(GuestIdService::class)->persist($apply->id, $idDoc);
            }

            AccessCardLog::query()->create([
                'card_number' => $card_number,
                'guest_applies_id' => $apply->id,
                'remark' => '進場'
            ]);

            return $apply;
        });

        //
        if ($alreadyCheckedIn) {
            // 重跑視為成功，但這次沒有寫入身分證資料，離線時預先寫出的加密影像檔要清掉避免殘留
            app(GuestIdService::class)->discard($idDoc);
            return;
        }

        try {
            $guest_first = $apply->guests->first();
            $name        = $guest_first?->name;
            $guest_count = $apply->guest_count;

            $this->sendEmailToCompany($apply->id, "【訪客系統】訪客進場通知", '您的訪客 '.$name.'('.$guest_count.'人)已抵達。');

            DashboardReporter::checkin($apply);   // 上報儀錶板：報到（交易已提交）
        } catch (\Throwable $th) {
            Log::warning('離線入場通知／上報失敗', [
                'reservation_id' => $reservation_id,
                'error' => get_class($th),
            ]);
        }
    }

    /**
     * 把「已經完成」的預約單結案（complete_status 0 → 1），可重複執行。
     * 三條規則各自獨立，用批次 update，不逐筆處理。
     */
    public function closeCompletedApplies(): array
    {
        $open = fn () => GuestApply::query()->where('complete_status', GuestApply::INCOMPLETE);

        // 1. 已取消、已拒絕：直接結案
        $cancelled = $open()
            ->whereIn('reservation_status', [GuestApply::STATUS_CANCELLED, GuestApply::STATUS_REJECTED])
            ->update(['complete_status' => GuestApply::COMPLETED]);

        // 2. 已有入場與離場時間：結案
        $visited = $open()
            ->whereNotNull('check_in_at')
            ->whereNotNull('check_out_at')
            ->update(['complete_status' => GuestApply::COMPLETED]);

        // 3. 預約結束時間已超過一天、仍沒有入場：視為未到，並結案
        $noShow = $open()
            ->whereIn('reservation_status', [
                GuestApply::STATUS_APPROVED,
                GuestApply::STATUS_EDIT_APPROVED,
                GuestApply::STATUS_NOTIFIED,
            ])
            ->whereNull('check_in_at')
            ->whereRaw('TIMESTAMP(visit_date, visit_end_time) < ?', [now()->subDay()])
            ->update([
                'reservation_status' => GuestApply::STATUS_NO_SHOW,
                'complete_status' => GuestApply::COMPLETED,
            ]);

        return compact('cancelled', 'visited', 'noShow');
    }

    /**
     * 檢查是否有到訪時間快結束的名單
     */
    public function checkEndTime()
    {
        $now = now();
        $setting = SystemConfig::query()->where('cfg_name','leave_remind_minutes')->first();
        $min = (int)$setting->cfg_value;
        return GuestApply::query()
            ->with(['guests', 'doorplate:id,company_name,floor', 'idDocument:id,guest_applies_id,guest_name'])
            ->where('reservation_status', GuestApply::STATUS_CHECKED_IN)
            ->where('visit_date', $now->toDateString())
            ->whereRaw('TIMESTAMP(visit_date, visit_end_time) < ? ', [$now->copy()->addMinutes($min)])
            ->get();
    }

    public function extend(int $id, string $end_time)
    {
        $apply = DB::connection('site_current')->transaction(function () use ($id, $end_time) {
            $apply = GuestApply::query()->lockForUpdate()->find($id);
            if (! $apply) {
                throw new RuntimeException(__('api.guest_apply.not_found'));
            }

            if($end_time < $apply->visit_start_time){
                throw new RuntimeException(__('api.guest_apply.invalid_time_range'));
            }

            $apply->update(['visit_end_time' => $end_time]);

            $this->accessService->extendAccess($apply->access_card_no, $end_time);

            return $apply;
        });

        return true;
    }

    /**
     * 寄信通知到訪者預約單已核准
     */
    public function sendEmail()
    {
        $allSuccess = true;

        $today = date('Y-m-d');
        $list = GuestApply::query()
            ->with(['guests'])
            ->where('visit_date' ,'>=', $today) //預約日期大於等於今天才做通知
            ->whereIn('reservation_status', [GuestApply::STATUS_APPROVED, GuestApply::STATUS_EDIT_APPROVED])
            ->get();

        foreach($list as $item){

            $code        = $item->fast_pass_code;
            $guest_first = $item->guests->first();
            $email       = $guest_first?->email;

            if (!empty($email)) {
                try {
                    $qrPng = $this->makeQrPng($code);

                    Mail::send('emails.guest_apply_notify', ['code' => $code, 'qrPng' => $qrPng], function ($message) use ($email) {
                        $message->to($email)
                            ->subject('【訪客系統】新訪客預約通知');
                    });


                } catch (\Throwable $e) {
                    Log::error('sendEmail failed: ' . $email, ['exception' => $e]);
                    $allSuccess = false;
                }
            }

            // 沒有拋例外，代表寄信呼叫成功，接著做後續狀態更改
            $item->update([
                'reservation_status' => GuestApply::STATUS_NOTIFIED,
            ]);
        }

        return $allSuccess;
    }

    /**
     * 提前寄信通知到訪者有預約
     */
    public function sendRemindEmail()
    {
        $allSuccess = true;

        $now = Carbon::now();
        $list = GuestApply::query()
            ->with(['guests'])
            ->where('is_auto_remind', 1) // 有開啟事前通知
            ->where('remind_status', 0) // 還未通知
            ->where('reservation_status', GuestApply::STATUS_NOTIFIED) // 已完成通知過審的才做提醒
            ->get();

        foreach($list as $item){
            $guest_first = $item->guests->first();
            $email       = $guest_first?->email;

            $visitDate = trim((string) $item->visit_date); //到訪日期
            $dateOnly = substr($visitDate, 0, 10); // 例如 '2026-12-01'
            $visitStartTime = trim((string) $item->visit_start_time);
            $remindMinutes = is_numeric($item->remind_time) ? (int) $item->remind_time : 0; // 提前通知時間

            $visitCarbon = Carbon::parse($dateOnly . ' ' . $visitStartTime);
            $remindCarbon = $visitCarbon->copy()->subMinutes($remindMinutes);
            $visit_time = $visitCarbon->format('Y-m-d H:i:s'); //到訪時間

            $content = '提醒您，您在 '.$visit_time . '有一件預約，請準時抵達。';
            if ($remindMinutes > 0 && $now->greaterThanOrEqualTo($remindCarbon)) {
                if (!empty($email)) {
                    try {
                        Mail::raw($content, function ($message) use ($email) {
                            $message->to($email)
                                ->subject('【訪客系統】提醒您有預約');
                        });

                        Log::info('remind_status更新');
                        // 沒有拋例外，代表寄信呼叫成功，接著做後續狀態更改
                        $item->update([
                            'remind_status' => 1,
                        ]);

                        Log::info('remind_status完成');
                    } catch (\Throwable $e) {
                        Log::error('sendEmail failed: ' . $email, ['exception' => $e]);
                        $allSuccess = false;
                    }
                }
            }
        }

        return $allSuccess;
    }

    /** 產生內容為速通碼的 QR Code PNG 二進位資料（以 CID 內嵌於信件，Gmail 等不支援 data URI） */
    private function makeQrPng(string $content): string
    {
        $options = new QROptions([
            'outputType'   => QROutputInterface::GDIMAGE_PNG,
            'outputBase64' => false,
            'scale'        => 8,
            'quietzoneSize'=> 2,
        ]);

        return (new QRCode($options))->render($content);
    }

    /**
     * 寄信受訪者公司
     */
    public function sendEmailToCompany(int $id, string $title, string $content)
    {
        $list = GuestApply::query()->with(['guests'])->find($id);
        $member = GuestCompanyMember::query()
            ->with('user:id,email')
            ->where('doorplate_id', $list->doorplate_id)
            ->where('member_type', GuestCompanyMember::TYPE_ADMIN)
            ->first();

        $email       = $member?->user?->email;

        if (!empty($email)) {
            try {
                Mail::raw($content, function ($message) use ($email, $title) {
                    $message->to($email)
                        ->subject($title);
                });

            } catch (\Throwable $e) {

            }
        }
    }


    /** 時段格式為 HH:mm~HH:mm（格式已由 Controller 驗證），結束時間必須晚於開始時間 */
    private function assertTimeRange(string $start, string $end): void
    {
        if (strcmp($end, $start) <= 0) {
            throw new RuntimeException(__('api.guest_apply.invalid_time_range'));
        }
    }

    /** 名單人數不可超過「來訪人數」（來訪人數可大於名單，代表其餘同行者不另外登記） */
    private function assertVisitorCount(int $visitorCount, array $visitors): void
    {
        if (count($visitors) > $visitorCount) {
            throw new RuntimeException(__('api.guest_apply.visitor_count_mismatch', ['count' => count($visitors), 'max' => $visitorCount]));
        }
    }

    /** 已報到不可異動 */
    private function assertMutable(GuestApply $apply, array $allowedStatuses): void
    {
        if ($apply->check_in_at !== null) {
            throw new RuntimeException(__('api.guest_apply.already_checked_in'));
        }

        if (!in_array($apply->reservation_status, $allowedStatuses, true)) {
            throw new RuntimeException(__('api.guest_apply.status_not_editable'));
        }
    }

    /** 產生下一個單號：GA + 日期 + 當日 4 位流水號；唯一性最終由資料庫唯一索引保證 */
    private function nextAppliesNo(): string
    {
        $prefix = 'GA'.now()->format('Ymd');
        $last = GuestApply::withTrashed()
            ->where('reservation_id', 'like', $prefix.'%')
            ->orderByDesc('reservation_id')
            ->value('reservation_id');

        $seq = $last ? ((int) substr($last, -4)) + 1 : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    /** 產生不與現有資料重複的驗證碼 */
    private function uniqueCode(string $column, callable $generator): string
    {
        do {
            $code = $generator();
        } while (GuestApply::query()->where($column, $code)->exists());

        return $code;
    }

}
