<?php

/* *****************************************
File: GuestIdDocument.php
Author: cliffdean
Date: 2026-12-22
Description: 訪客身分證資料 Model（姓名、號碼存脫敏值與密文，影像為加密檔路徑）
***************************************** */

namespace App\Api\Guest\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GuestIdDocument extends Model
{
    /** 證件類型 */
    public const TYPE_TWID = 'twid';             // 身分證
    public const TYPE_PASSPORT = 'passport';     // 護照
    public const TYPE_INSURANCE = 'insurance';   // 健保卡
    public const TYPES = [self::TYPE_TWID, self::TYPE_PASSPORT, self::TYPE_INSURANCE];

    protected $connection = 'site_current';

    protected $table = 'guest_id_documents';

    protected $fillable = [
        'guest_applies_id', 'guest_id_type',
        'guest_name_masked', 'guest_name_enc',
        'guest_id_number_masked', 'guest_id_number_enc',
        'passport_number_masked', 'passport_number_enc',
        'image_path', 'image_mime', 'image_size', 'kiosk_id',
    ];

    // 密文欄位不外洩：被誤序列化（toArray／toJson）時直接排除
    protected $hidden = ['guest_name_enc', 'guest_id_number_enc', 'passport_number_enc', 'image_path'];

    public function apply(): BelongsTo
    {
        return $this->belongsTo(GuestApply::class, 'guest_applies_id');
    }
}
