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
     * 訪客機寫入前的準備：驗證、加密、脫敏、把影像加密後寫檔。回傳要寫入資料表的欄位；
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
            'guest_name_masked' => GuestIdCrypto::maskName($guestName),
            'guest_name_enc' => GuestIdCrypto::encryptText($guestName),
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
     * 後台授權解密查看姓名與身分證號。不論成功與否都寫查看日誌。
     *
     * @throws RuntimeException 404 找不到預約單或沒有留存資料
     */
    public function info(int $applyId, ?User $user, ?string $ip, ?string $userAgent): array
    {
        $fields = ['guest_name'];
        // 日誌欄位依這筆資料實際有的號碼欄位記錄
        $docPeek = GuestIdDocument::query()->where('guest_applies_id', $applyId)->first(['guest_id_number_enc', 'passport_number_enc']);
        if ($docPeek?->guest_id_number_enc !== null) {
            $fields[] = 'guest_id_number';
        }
        if ($docPeek?->passport_number_enc !== null) {
            $fields[] = 'passport_number';
        }

        [$apply, $doc] = $this->locate($applyId, GuestIdViewLog::ACTION_INFO, $fields, $user, $ip, $userAgent);

        try {
            $result = [
                'id' => $apply->id,
                'reservation_id' => $apply->reservation_id,
                'guest_id_type' => $doc->guest_id_type,
                'guest_name' => GuestIdCrypto::decryptText($doc->guest_name_enc),
                'guest_id_number' => $doc->guest_id_number_enc !== null ? GuestIdCrypto::decryptText($doc->guest_id_number_enc) : null,
                'passport_number' => $doc->passport_number_enc !== null ? GuestIdCrypto::decryptText($doc->passport_number_enc) : null,
            ];
        } catch (\DomainException $e) {
            $this->writeLog($user, $apply, GuestIdViewLog::ACTION_INFO, $fields, GuestIdViewLog::RESULT_ERROR, $ip, $userAgent);
            Log::error('訪客身分證資料解密失敗', ['guest_applies_id' => $applyId, 'error' => $e->getMessage()]);
            throw new \DomainException(__('api.guest_id.decrypt_failed'), 0, $e);
        }

        $this->writeLog($user, $apply, GuestIdViewLog::ACTION_INFO, $fields, GuestIdViewLog::RESULT_SUCCESS, $ip, $userAgent);

        return $result;
    }

    /**
     * 後台授權解密查看身分證影像，回傳 base64。不論成功與否都寫查看日誌。
     *
     * @throws RuntimeException 404 找不到預約單、沒有留存資料或沒有影像
     */
    public function image(int $applyId, ?User $user, ?string $ip, ?string $userAgent): array
    {
        [$apply, $doc] = $this->locate($applyId, GuestIdViewLog::ACTION_IMAGE, ['guest_id_image'], $user, $ip, $userAgent, true);

        try {
            $blob = $this->disk()->get($doc->image_path);
            if ($blob === null) {
                throw new \DomainException('加密影像檔不存在');
            }
            $binary = GuestIdCrypto::decryptBinary($blob);
        } catch (\DomainException $e) {
            $this->writeLog($user, $apply, GuestIdViewLog::ACTION_IMAGE, ['guest_id_image'], GuestIdViewLog::RESULT_ERROR, $ip, $userAgent);
            Log::error('訪客身分證影像解密失敗', ['guest_applies_id' => $applyId, 'error' => $e->getMessage()]);
            throw new \DomainException(__('api.guest_id.decrypt_failed'), 0, $e);
        }

        $this->writeLog($user, $apply, GuestIdViewLog::ACTION_IMAGE, ['guest_id_image'], GuestIdViewLog::RESULT_SUCCESS, $ip, $userAgent);

        return [
            'id' => $apply->id,
            'reservation_id' => $apply->reservation_id,
            'mime' => $doc->image_mime,
            'image_base64' => base64_encode($binary),
        ];
    }

    /** 查看日誌列表 */
    public function logs(?int $applyId, ?string $reservationId, ?int $userId, ?string $action, ?string $dateFrom, ?string $dateTo): Builder
    {
        $query = GuestIdViewLog::query()->orderByDesc('id');

        if ($applyId !== null) {
            $query->where('guest_applies_id', $applyId);
        }
        if (! empty($reservationId)) {
            $query->where('reservation_id', $reservationId);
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
    private function locate(int $applyId, string $action, array $fields, ?User $user, ?string $ip, ?string $userAgent, bool $needImage = false): array
    {
        // 公司端口即使被誤給權限也不可查看；這是第二道防線，第一道是路由權限碼不發給公司角色
        if (GuestCompanyContext::doorplateId() !== null) {
            throw new RuntimeException(__('api.guest_id.not_found'), 404);
        }

        $apply = GuestApply::query()->find($applyId);
        if (! $apply) {
            $this->writeLog($user, null, $action, $fields, GuestIdViewLog::RESULT_NOT_FOUND, $ip, $userAgent, $applyId);
            throw new RuntimeException(__('api.guest_id.not_found'), 404);
        }

        $doc = GuestIdDocument::query()->where('guest_applies_id', $apply->id)->first();
        if (! $doc || ($needImage && ! $doc->image_path)) {
            $this->writeLog($user, $apply, $action, $fields, GuestIdViewLog::RESULT_NOT_FOUND, $ip, $userAgent);
            throw new RuntimeException(__('api.guest_id.not_found'), 404);
        }

        return [$apply, $doc];
    }

    private function writeLog(?User $user, ?GuestApply $apply, string $action, array $fields, string $result, ?string $ip, ?string $userAgent, ?int $applyId = null): void
    {
        GuestIdViewLog::query()->create([
            'user_id' => $user?->id,
            'user_name' => $user?->name,
            'guest_applies_id' => $apply?->id ?? $applyId ?? 0,
            'reservation_id' => $apply?->reservation_id,
            'action' => $action,
            'fields' => $fields,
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
