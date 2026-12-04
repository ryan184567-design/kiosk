<?php

/* *****************************************
File: Advertisement.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-12-04
Description: 訪客機廣告 Model（子站庫，固定使用 site_current 連線）
***************************************** */

namespace App\Api\Advertisement\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Advertisement extends Model
{
    use SoftDeletes;

    public const TYPE_IMAGE = 'image';
    public const TYPE_VIDEO = 'video';

    /** 允許上傳的素材：伺服器偵測到的 MIME => [素材類型, 儲存副檔名] */
    public const ALLOWED_MIMES = [
        'image/jpeg' => [self::TYPE_IMAGE, 'jpg'],
        'image/png' => [self::TYPE_IMAGE, 'png'],
        'image/gif' => [self::TYPE_IMAGE, 'gif'],
        'image/webp' => [self::TYPE_IMAGE, 'webp'],
        'video/mp4' => [self::TYPE_VIDEO, 'mp4'],
        'video/webm' => [self::TYPE_VIDEO, 'webm'],
    ];

    /** 單檔大小上限（KB） */
    public const MAX_IMAGE_KB = 10240;
    public const MAX_VIDEO_KB = 307200;

    /** 圖片未指定時的預設顯示秒數 */
    public const DEFAULT_IMAGE_DURATION = 10;

    protected $connection = 'site_current';

    protected $table = 'advertisements';

    protected $fillable = [
        'title', 'media_type', 'file_path', 'original_name', 'mime_type', 'file_size', 'sha256',
        'duration', 'sort', 'is_enabled', 'start_at', 'end_at', 'daily_start', 'daily_end', 'weekdays', 'kiosk_ids',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'start_at' => 'datetime',
            'end_at' => 'datetime',
            'weekdays' => 'array',
            'kiosk_ids' => 'array',
            'file_size' => 'integer',
            'duration' => 'integer',
            'sort' => 'integer',
        ];
    }

    /** 這則廣告是否要給這台訪客機（kiosk_ids 為空代表全部訪客機） */
    public function targetsKiosk(string $kioskId): bool
    {
        return empty($this->kiosk_ids) || in_array($kioskId, $this->kiosk_ids, true);
    }
}
