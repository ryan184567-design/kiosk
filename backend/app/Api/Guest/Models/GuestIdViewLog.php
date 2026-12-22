<?php

/* *****************************************
File: GuestIdViewLog.php
Author: cliffdean
Date: 2026-12-22
Description: 訪客身分證資料查看日誌 Model（只增不改、不可刪除）
***************************************** */

namespace App\Api\Guest\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class GuestIdViewLog extends Model
{
    public const ACTION_INFO = 'view_info';
    public const ACTION_IMAGE = 'view_image';

    public const RESULT_SUCCESS = 'success';
    public const RESULT_NOT_FOUND = 'not_found';
    public const RESULT_ERROR = 'error';

    protected $connection = 'site_current';

    protected $table = 'guest_id_view_logs';

    public $timestamps = false;

    protected $fillable = [
        'user_id', 'user_name', 'guest_applies_id', 'reservation_id',
        'action', 'fields', 'result', 'ip', 'user_agent', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'fields' => 'array',
            'created_at' => 'datetime',
        ];
    }

    // 稽核日誌不可被應用程式改寫或刪除
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('查看日誌不可修改'));
        static::deleting(fn () => throw new LogicException('查看日誌不可刪除'));
    }
}
