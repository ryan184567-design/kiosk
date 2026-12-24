<?php

/* *****************************************
File: GuestIdService.php
Author: cliffdean
Date: 2026-12-22
Description: 訪客身分證資料 Service：訪客機寫入（加密＋脫敏）、後台授權解密查看、查看日誌、到期清除。
***************************************** */

namespace App\Api\Guest\Services;

use App\Api\Guest\Models\GuestApply;
use App\Api\Guest\Models\GuestIdDocument;
use App\Api\Guest\Models\GuestIdViewLog;
use App\Api\Guest\Support\GuestCompanyContext;
use App\Api\Guest\Support\GuestIdCrypto;
use App\Api\User\Models\User;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class GuestIdService
{
    private const ALLOWED_MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png'];

    /** base64 字串長度上限：依影像大小上限（KB）換算，並留 data URL 前綴的餘裕 */
    public static function maxBase64Length(): int
    {
        return (int) ceil(config('guest.id_image_max_kb') * 1024 * 4 / 3) + 100;
    }

    public function enabled(): bool
    {
        return (bool) config('guest.id_store_enabled');
    }

    /**
     * 訪客機寫入前的準備：驗證、證件號碼加密與脫敏（姓名明文）、把影像加密後寫檔。回傳要寫入資料表的欄位；
     * 總開關關閉、或沒有任何身分證資料時回傳 null（欄位一律忽略）。
     * 先寫檔、後寫資料表：之後資料表交易失敗時，呼叫端要呼叫 discard() 清掉檔案。
     *
     * @throws RuntimeException 證件類型不合法、護照類型未帶護照號碼、影像不是合法 base64／JPEG／PNG 或超過大小上限（422）
     */
    public function prepare(?string $guestName, ?string $idType, ?string $idNumber, ?string $passportNumber, ?string $imageBase64, ?string $kioskId): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        // 沒帶證件類型視為身分證（相容舊版訪客機）
        $idType = trim((string) $idType) === '' ? GuestIdDocument::TYPE_TWID : trim((string) $idType);
        if (! in_array($idType, GuestIdDocument::TYPES, true)) {
            throw new RuntimeException(__('api.guest_id.type_invalid'));
        }

        // 號碼欄位依證件類型取用：護照用 passport_number，身分證／健保卡用 guest_id_number；不對應的欄位忽略
        $isPassport = $idType === GuestIdDocument::TYPE_PASSPORT;
        $idNumber = $isPassport ? '' : trim((string) $idNumber);
        $passportNumber = $isPassport ? trim((string) $passportNumber) : '';
        // 護照類型一定要有護照號碼（只傳影像也不行）
        if ($isPassport && $passportNumber === '') {
            throw new RuntimeException(__('api.guest_id.passport_number_required'));
        }

        $imageBase64 = trim((string) $imageBase64);
        if ($idNumber === '' && $passportNumber === '' && $imageBase64 === '') {
            return null;
        }

        $guestName = trim((string) $guestName);

        $image = null;
        if ($imageBase64 !== '') {
            $image = $this->decodeImage($imageBase64);
        }

        $attrs = [
            'guest_id_type' => $idType,
            'guest_name' => mb_substr($guestName, 0, 100),
            'guest_id_number_masked' => $idNumber !== '' ? GuestIdCrypto::maskIdNumber($idNumber) : null,
            'guest_id_number_enc' => $idNumber !== '' ? GuestIdCrypto::encryptText($idNumber) : null,
            'passport_number_masked' => $passportNumber !== '' ? GuestIdCrypto::maskIdNumber($passportNumber) : null,
            'passport_number_enc' => $passportNumber !== '' ? GuestIdCrypto::encryptText($passportNumber) : null,
            'image_path' => null,
            'image_mime' => null,
            'image_size' => null,
            'kiosk_id' => $kioskId,
        ];

        if ($image !== null) {
            $path = trim(config('guest.id_image_dir'), '/').'/'.now()->format('Ym').'/'.Str::uuid()->toString().'.enc';
            $this->disk()->put($path, GuestIdCrypto::encryptBinary($image['binary']));

            $attrs['image_path'] = $path;
            $attrs['image_mime'] = $image['mime'];
            $attrs['image_size'] = strlen($image['binary']);
        }

        return $attrs;
    }

    /** 寫入資料表（與預約單一對一，重複報到時覆寫並清掉舊影像檔） */
    public function persist(int $applyId, array $attrs): GuestIdDocument
    {
        $doc = GuestIdDocument::query()->where('guest_applies_id', $applyId)->first();
        $oldPath = $doc?->image_path;

        $doc = GuestIdDocument::query()->updateOrCreate(['guest_applies_id' => $applyId], $attrs);

        if ($oldPath && $oldPath !== $attrs['image_path']) {
            $this->disk()->delete($oldPath);
        }

        return $doc;
    }

    /** persist 前就失敗時，清掉 prepare 已經寫出的影像檔 */
    public function discard(?array $attrs): void
    {
        if (! empty($attrs['image_path'])) {
            $this->disk()->delete($attrs['image_path']);
        }
    }

    /**
     * 後台授權解密查看證件號碼（姓名為明文一併回傳）。不論成功與否都寫查看日誌。
     *
     * @throws RuntimeException 404 找不到預約單或沒有留存資料
     */
    public function info(int $applyId, ?User $user, ?string $ip, ?string $userAgent): array
    {
        [$apply, $doc] = $this->locate($applyId, GuestIdViewLog::ACTION_INFO, $user, $ip, $userAgent);

        try {
            $result = [
                'id' => $apply->id,
                'reservation_id' => $apply->reservation_id,
                'guest_id_type' => $doc->guest_id_type,
                'guest_name' => $doc->guest_name,
                'guest_id_number' => $doc->guest_id_number_enc !== null ? GuestIdCrypto::decryptText($doc->guest_id_number_enc) : null,
                'passport_number' => $doc->passport_number_enc !== null ? GuestIdCrypto::decryptText($doc->passport_number_enc) : null,
            ];
        } catch (\DomainException $e) {
            $this->writeLog($user, $apply, $doc, GuestIdViewLog::ACTION_INFO, GuestIdViewLog::RESULT_ERROR, $ip, $userAgent);
            Log::error('訪客身分證資料解密失敗', ['guest_applies_id' => $applyId, 'error' => $e->getMessage()]);
            throw new \DomainException(__('api.guest_id.decrypt_failed'), 0, $e);
        }

        $this->writeLog($user, $apply, $doc, GuestIdViewLog::ACTION_INFO, GuestIdViewLog::RESULT_SUCCESS, $ip, $userAgent);

        return $result;
    }

    /**
     * 後台授權解密查看身分證影像，回傳 base64。不論成功與否都寫查看日誌。
     *
     * @throws RuntimeException 404 找不到預約單、沒有留存資料或沒有影像
     */
    public function image(int $applyId, ?User $user, ?string $ip, ?string $userAgent): array
    {
        [$apply, $doc] = $this->locate($applyId, GuestIdViewLog::ACTION_IMAGE, $user, $ip, $userAgent, true);

        try {
            $blob = $this->disk()->get($doc->image_path);
            if ($blob === null) {
                throw new \DomainException('加密影像檔不存在');
            }
            $binary = GuestIdCrypto::decryptBinary($blob);
        } catch (\DomainException $e) {
            $this->writeLog($user, $apply, $doc, GuestIdViewLog::ACTION_IMAGE, GuestIdViewLog::RESULT_ERROR, $ip, $userAgent);
            Log::error('訪客身分證影像解密失敗', ['guest_applies_id' => $applyId, 'error' => $e->getMessage()]);
            throw new \DomainException(__('api.guest_id.decrypt_failed'), 0, $e);
        }

        $this->writeLog($user, $apply, $doc, GuestIdViewLog::ACTION_IMAGE, GuestIdViewLog::RESULT_SUCCESS, $ip, $userAgent);

        return [
            'id' => $apply->id,
            'reservation_id' => $apply->reservation_id,
            'mime' => $doc->image_mime,
            'image_base64' => base64_encode($binary),
        ];
    }

    /**
     * 非解密查看的日誌：畫面上出現的是脫敏後的證件資訊（訪客記錄列表、詳情）時，
     * 對每一位「有留存證件資料」的人各記一筆（沒有證件資料的人畫面上沒有證件資訊，不記），
     * 這樣才能回答「某人的證件資訊被誰看過」。一次請求用批次寫入。
     * 記錄失敗只寫系統錯誤日誌、不讓列表打不開（解密查看則是記不了就不回資料）。
     *
     * @param iterable<GuestApply> $applies 已預先載入 idDocument 的預約單
     */
    public function logMaskedView(iterable $applies, string $action, ?User $user, ?string $ip, ?string $userAgent): void
    {
        $now = now();
        $ua = $userAgent !== null ? mb_substr($userAgent, 0, 255) : null;
        $rows = [];

        foreach ($applies as $apply) {
            $doc = $apply->idDocument;
            if (! $doc) {
                continue;
            }
            $rows[] = [
                'user_id' => $user?->id,
                'user_name' => $user?->name,
                'guest_applies_id' => $apply->id,
                'reservation_id' => $apply->reservation_id,
                'guest_id_document_id' => $doc->id,
                'guest_name' => $doc->guest_name,
                'guest_id_type' => $doc->guest_id_type,
                'guest_id_number_masked' => $doc->guest_id_number_masked ?? $doc->passport_number_masked,
                'action' => $action,
                'result' => GuestIdViewLog::RESULT_SUCCESS,
                'ip' => $ip,
                'user_agent' => $ua,
                'created_at' => $now,
            ];
        }

        if ($rows === []) {
            return;
        }

        try {
            foreach (array_chunk($rows, 500) as $chunk) {
                GuestIdViewLog::query()->insert($chunk);
            }
        } catch (\Throwable $e) {
            Log::error('訪客證件脫敏資訊查看日誌寫入失敗', ['action' => $action, 'rows' => count($rows), 'error' => $e->getMessage()]);
        }
    }

    /** 查看日誌列表 */
    public function logs(?int $applyId, ?string $reservationId, ?string $guestName, ?int $userId, ?string $action, ?string $dateFrom, ?string $dateTo): Builder
    {
        $query = GuestIdViewLog::query()->orderByDesc('id');

        if ($applyId !== null) {
            $query->where('guest_applies_id', $applyId);
        }
        if (! empty($reservationId)) {
            $query->where('reservation_id', $reservationId);
        }
        if (! empty($guestName)) {
            // 被查看者姓名（模糊）：回答「某人的證件資料有誰看過」
            $query->where('guest_name', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $guestName).'%');
        }
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }
        if (! empty($action)) {
            $query->where('action', $action);
        }
        if (! empty($dateFrom)) {
            $query->where('created_at', '>=', $dateFrom.' 00:00:00');
        }
        if (! empty($dateTo)) {
            $query->where('created_at', '<=', $dateTo.' 23:59:59');
        }

        return $query;
    }

    /**
     * 按帳號彙總：每個帳號在期間內對證件資料做了哪些操作、各幾次、查看了幾位不同的人，
     * 用來一眼看出誰查得特別多、誰解密過資料。明細用 logs()（user_id 篩選）。
     * 只算成功的查看（result=success）；查無資料與解密失敗另外列次數，方便發現異常嘗試。
     */
    public function logSummary(?string $dateFrom, ?string $dateTo, ?int $userId): Builder
    {
        $a = fn (string $act) => 'SUM(CASE WHEN action = \''.$act.'\' AND result = \'success\' THEN 1 ELSE 0 END)';

        $query = GuestIdViewLog::query()
            ->selectRaw('user_id')
            ->selectRaw('MAX(user_name) AS user_name')
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw($a(GuestIdViewLog::ACTION_INFO).' AS decrypt_info_count')
            ->selectRaw($a(GuestIdViewLog::ACTION_IMAGE).' AS decrypt_image_count')
            ->selectRaw($a(GuestIdViewLog::ACTION_LIST).' AS list_count')
            ->selectRaw($a(GuestIdViewLog::ACTION_DETAIL).' AS detail_count')
            ->selectRaw('COUNT(DISTINCT CASE WHEN result = \'success\' THEN guest_id_document_id END) AS distinct_guests')
            ->selectRaw('COUNT(DISTINCT CASE WHEN action IN (\''.GuestIdViewLog::ACTION_INFO.'\', \''.GuestIdViewLog::ACTION_IMAGE.'\') AND result = \'success\' THEN guest_id_document_id END) AS distinct_decrypted_guests')
            ->selectRaw('SUM(CASE WHEN result <> \'success\' THEN 1 ELSE 0 END) AS failed_count')
            ->selectRaw('COUNT(DISTINCT ip) AS distinct_ips')
            ->selectRaw('MIN(created_at) AS first_at')
            ->selectRaw('MAX(created_at) AS last_at')
            ->groupBy('user_id')
            ->orderByRaw('SUM(CASE WHEN action IN (\''.GuestIdViewLog::ACTION_INFO.'\', \''.GuestIdViewLog::ACTION_IMAGE.'\') THEN 1 ELSE 0 END) DESC')
            ->orderByDesc('total');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }
        if (! empty($dateFrom)) {
            $query->where('created_at', '>=', $dateFrom.' 00:00:00');
        }
        if (! empty($dateTo)) {
            $query->where('created_at', '<=', $dateTo.' 23:59:59');
        }

        return $query;
    }

    /** 清除預約單的身分證資料與加密影像檔（資料清除排程呼叫；查看日誌依稽核需求保留） */
    public function purgeByApplyIds(array $applyIds): int
    {
        if ($applyIds === []) {
            return 0;
        }

        $docs = GuestIdDocument::query()->whereIn('guest_applies_id', $applyIds)->get();
        foreach ($docs as $doc) {
            if ($doc->image_path) {
                $this->disk()->delete($doc->image_path);
            }
        }

        return GuestIdDocument::query()->whereIn('guest_applies_id', $applyIds)->delete();
    }

    /** @return array{0: GuestApply, 1: GuestIdDocument} */
    private function locate(int $applyId, string $action, ?User $user, ?string $ip, ?string $userAgent, bool $needImage = false): array
    {
        // 公司端口即使被誤給權限也不可查看；這是第二道防線，第一道是路由權限碼不發給公司角色
        if (GuestCompanyContext::doorplateId() !== null) {
            throw new RuntimeException(__('api.guest_id.not_found'), 404);
        }

        $apply = GuestApply::query()->find($applyId);
        if (! $apply) {
            $this->writeLog($user, null, null, $action, GuestIdViewLog::RESULT_NOT_FOUND, $ip, $userAgent, $applyId);
            throw new RuntimeException(__('api.guest_id.not_found'), 404);
        }

        $doc = GuestIdDocument::query()->where('guest_applies_id', $apply->id)->first();
        if (! $doc || ($needImage && ! $doc->image_path)) {
            $this->writeLog($user, $apply, $doc, $action, GuestIdViewLog::RESULT_NOT_FOUND, $ip, $userAgent);
            throw new RuntimeException(__('api.guest_id.not_found'), 404);
        }

        return [$apply, $doc];
    }

    /**
     * 寫查看日誌：記錄「誰（操作者、IP）在何時查看了誰（被查看者姓名、證件類型、脫敏證件號）的證件資料」。
     * 被查看者資料是當下快照，之後證件資料被清除或修改，日誌仍能回答「某人的資料有誰看過」。
     */
    private function writeLog(?User $user, ?GuestApply $apply, ?GuestIdDocument $doc, string $action, string $result, ?string $ip, ?string $userAgent, ?int $applyId = null): void
    {
        GuestIdViewLog::query()->create([
            'user_id' => $user?->id,
            'user_name' => $user?->name,
            'guest_applies_id' => $apply?->id ?? $applyId ?? 0,
            'reservation_id' => $apply?->reservation_id,
            'guest_id_document_id' => $doc?->id,
            'guest_name' => $doc?->guest_name,
            'guest_id_type' => $doc?->guest_id_type,
            'guest_id_number_masked' => $doc?->guest_id_number_masked ?? $doc?->passport_number_masked,
            'action' => $action,
            'result' => $result,
            'ip' => $ip,
            'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
            'created_at' => now(),
        ]);
    }

    /** @return array{binary: string, mime: string} */
    private function decodeImage(string $base64): array
    {
        // 容許 data URL 前綴（data:image/jpeg;base64,...）
        if (str_starts_with($base64, 'data:')) {
            $pos = strpos($base64, ',');
            $base64 = $pos === false ? '' : substr($base64, $pos + 1);
        }

        $binary = base64_decode($base64, true);
        if ($binary === false || $binary === '') {
            throw new RuntimeException(__('api.guest_id.image_invalid'));
        }
        if (strlen($binary) > config('guest.id_image_max_kb') * 1024) {
            throw new RuntimeException(__('api.guest_id.image_too_large', ['max' => config('guest.id_image_max_kb')]));
        }

        // 以內容判斷 MIME，不信任前綴
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($binary);
        if (! isset(self::ALLOWED_MIMES[$mime])) {
            throw new RuntimeException(__('api.guest_id.image_invalid'));
        }

        return ['binary' => $binary, 'mime' => $mime];
    }

    private function disk()
    {
        return Storage::disk(config('guest.id_image_disk'));
    }
}
