<?php

/* *****************************************
File: AdvertisementService.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-12-04
Description: 訪客機廣告 Service：素材上傳與替換、播放設定、排序，以及產生訪客機同步清單。
素材存在私有磁碟（local，storage/app/private/uploads/advertisement），不對外公開，一律經認證的下載接口取得；
檔名為系統產生的隨機值，不使用上傳者提供的檔名。
***************************************** */

namespace App\Api\Advertisement\Services;

use App\Api\Advertisement\Models\Advertisement;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class AdvertisementService
{
    public const DISK = 'local';
    public const DIR = 'advertisement';

    public function list(?string $mediaType = null, ?bool $enabled = null, ?string $keyword = null): Builder
    {
        $query = Advertisement::query()->orderBy('sort')->orderBy('id');

        if ($mediaType !== null) {
            $query->where('media_type', $mediaType);
        }
        if ($enabled !== null) {
            $query->where('is_enabled', $enabled);
        }
        if ($keyword !== null && $keyword !== '') {
            $query->where('title', 'like', '%'.addcslashes($keyword, '%_\\').'%');
        }

        return $query;
    }

    public function find(int $id): Advertisement
    {
        return Advertisement::query()->find($id) ?? throw new RuntimeException(__('api.advertisement.not_found'), 404);
    }

    /** 新增廣告：上傳素材並建立播放設定，順序預設排在最後 */
    public function create(UploadedFile $file, array $data): Advertisement
    {
        $stored = $this->storeFile($file);

        try {
            return Advertisement::query()->create($this->normalize($data) + $stored + [
                'sort' => (int) Advertisement::query()->max('sort') + 1,
            ]);
        } catch (\Throwable $e) {
            Storage::disk(self::DISK)->delete($stored['file_path']);
            throw $e;
        }
    }

    /** 修改播放設定（不含素材）；只更新有傳入的欄位 */
    public function update(int $id, array $data): Advertisement
    {
        $ad = $this->find($id);
        $ad->update($this->normalize($data, $ad));

        return $ad->refresh();
    }

    /** 替換素材：新檔存好後才換掉資料並刪舊檔，素材類型可以改變 */
    public function replaceFile(int $id, UploadedFile $file): Advertisement
    {
        $ad = $this->find($id);
        $oldPath = $ad->file_path;
        $stored = $this->storeFile($file);

        try {
            $ad->update($stored);
        } catch (\Throwable $e) {
            Storage::disk(self::DISK)->delete($stored['file_path']);
            throw $e;
        }

        Storage::disk(self::DISK)->delete($oldPath);

        return $ad->refresh();
    }

    public function delete(int $id): void
    {
        $ad = $this->find($id);
        $path = $ad->file_path;
        $ad->delete();
        Storage::disk(self::DISK)->delete($path);
    }

    /**
     * 調整播放順序：依傳入的 id 先後排成 1、2、3…；沒列出的廣告排在這些之後，維持原相對順序。
     *
     * @param  array<int, int>  $ids
     */
    public function reorder(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if (Advertisement::query()->whereIn('id', $ids)->count() !== count($ids)) {
            throw new RuntimeException(__('api.advertisement.not_found'), 404);
        }

        DB::connection('site_current')->transaction(function () use ($ids) {
            $rest = Advertisement::query()->whereNotIn('id', $ids)->orderBy('sort')->orderBy('id')->pluck('id')->all();

            foreach ([...$ids, ...$rest] as $index => $id) {
                Advertisement::query()->whereKey($id)->update(['sort' => $index + 1]);
            }
        });
    }

    /**
     * 訪客機同步清單：這台訪客機「目前與未來」會用到的所有廣告（已停用、已過期、不屬於這台的不給）。
     * 即使現在不在播放時段也一併給，讓訪客機先把素材抓回去，離線時依本機時間自行判斷要不要播。
     * version 是整份清單內容的雜湊，內容有任何變動（素材、順序、播放設定）就會不同，訪客機帶回來比對即可知道要不要更新。
     *
     * @return array{version: string, server_time: string, items: array<int, array<string, mixed>>}
     */
    public function manifest(string $kioskId): array
    {
        $now = now();

        $items = Advertisement::query()
            ->where('is_enabled', true)
            ->where(fn ($q) => $q->whereNull('end_at')->orWhere('end_at', '>=', $now))
            ->orderBy('sort')->orderBy('id')
            ->get()
            ->filter(fn (Advertisement $ad) => $ad->targetsKiosk($kioskId))
            ->values()
            ->map(fn (Advertisement $ad, int $index) => [
                'id' => $ad->id,
                'title' => $ad->title,
                'order' => $index + 1,
                'media_type' => $ad->media_type,
                'mime_type' => $ad->mime_type,
                'file_url' => url("/api/factory/advertisement/files/{$ad->id}").'?'.http_build_query(['kiosk_id' => $kioskId]),
                'file_size' => $ad->file_size,
                'sha256' => $ad->sha256,
                'duration' => $ad->media_type === Advertisement::TYPE_IMAGE
                    ? ($ad->duration ?? Advertisement::DEFAULT_IMAGE_DURATION)
                    : $ad->duration,
                'schedule' => [
                    'start_at' => $ad->start_at?->format('Y-m-d H:i:s'),
                    'end_at' => $ad->end_at?->format('Y-m-d H:i:s'),
                    'daily_start' => $ad->daily_start,
                    'daily_end' => $ad->daily_end,
                    'weekdays' => $ad->weekdays ?: null,
                ],
            ])
            ->all();

        return [
            'version' => sha1(json_encode($items)),
            'server_time' => $now->format('Y-m-d H:i:s'),
            'items' => $items,
        ];
    }

    /** 取得這台訪客機可下載的廣告（規則同 manifest：已停用、已過期、不屬於這台的視為不存在） */
    public function downloadable(int $id, string $kioskId): Advertisement
    {
        $ad = Advertisement::query()
            ->where('is_enabled', true)
            ->where(fn ($q) => $q->whereNull('end_at')->orWhere('end_at', '>=', now()))
            ->find($id);

        if (! $ad || ! $ad->targetsKiosk($kioskId) || ! Storage::disk(self::DISK)->exists($ad->file_path)) {
            throw new RuntimeException(__('api.advertisement.not_found'), 404);
        }

        return $ad;
    }

    public function absolutePath(Advertisement $ad): string
    {
        return Storage::disk(self::DISK)->path($ad->file_path);
    }

    /** 驗證並存放素材；類型以伺服器偵測的 MIME 為準，不信任上傳者的副檔名或宣告的類型 */
    private function storeFile(UploadedFile $file): array
    {
        $mime = (string) $file->getMimeType();
        [$type, $ext] = Advertisement::ALLOWED_MIMES[$mime] ?? throw new RuntimeException(__('api.advertisement.mime_not_allowed'));

        $maxKb = $type === Advertisement::TYPE_IMAGE ? Advertisement::MAX_IMAGE_KB : Advertisement::MAX_VIDEO_KB;
        if ($file->getSize() > $maxKb * 1024) {
            throw new RuntimeException(__('api.advertisement.file_too_large', ['type' => __("api.advertisement.type.{$type}"), 'max' => $maxKb / 1024]));
        }

        $path = Storage::disk(self::DISK)->putFileAs(self::DIR, $file, (string) Str::ulid().'.'.$ext);

        if ($path === false) {
            throw new RuntimeException(__('api.advertisement.store_failed'));
        }

        return [
            'media_type' => $type,
            'file_path' => $path,
            'original_name' => Str::limit(basename((string) $file->getClientOriginalName()), 255, ''),
            'mime_type' => $mime,
            'file_size' => $file->getSize(),
            'sha256' => hash_file('sha256', $file->getRealPath()),
        ];
    }

    /** 整理播放設定並檢查跨欄位規則；$current 為修改時的現有資料，用來合併後一起檢查 */
    private function normalize(array $data, ?Advertisement $current = null): array
    {
        if (array_key_exists('kiosk_ids', $data) && is_array($data['kiosk_ids'])) {
            $data['kiosk_ids'] = array_values(array_unique(array_map('strtoupper', $data['kiosk_ids']))) ?: null;
        }
        if (array_key_exists('weekdays', $data) && is_array($data['weekdays'])) {
            $days = array_values(array_unique(array_map('intval', $data['weekdays'])));
            sort($days);
            // 勾滿七天等同每天
            $data['weekdays'] = ($days === [] || count($days) === 7) ? null : $days;
        }

        $startAt = array_key_exists('start_at', $data) ? $data['start_at'] : $current?->start_at;
        $endAt = array_key_exists('end_at', $data) ? $data['end_at'] : $current?->end_at;
        if ($startAt && $endAt && strtotime((string) $endAt) < strtotime((string) $startAt)) {
            throw new RuntimeException(__('api.advertisement.end_before_start'));
        }

        // 每日時段起迄要成對，且不可相同（相同無法表示一段時間；要全天就都不填）
        $dailyStart = array_key_exists('daily_start', $data) ? $data['daily_start'] : $current?->daily_start;
        $dailyEnd = array_key_exists('daily_end', $data) ? $data['daily_end'] : $current?->daily_end;
        if (($dailyStart === null) !== ($dailyEnd === null) || ($dailyStart !== null && $dailyStart === $dailyEnd)) {
            throw new RuntimeException(__('api.advertisement.daily_range_invalid'));
        }

        return $data;
    }
}
