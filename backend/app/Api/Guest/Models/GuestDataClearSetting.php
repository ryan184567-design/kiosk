<?php

namespace App\Api\Guest\Models;

use Illuminate\Database\Eloquent\Model;

class GuestDataClearSetting extends Model
{
    public const TYPE_DAY   = 0;       // 時間類型:日
    public const TYPE_MONTH = 1;       // 時間類型:月
    public const TYPE_YEAR  = 2;       // 時間類型:年
    public const TYPE_SOFT_DEL = 0;    // 軟刪除
    public const TYPE_FOREVER_DEL = 1; // 永久刪除
    protected $connection = 'site_current';

    protected $table = 'guest_data_clear_setting';

    protected $fillable = [
        'time_type',
        'time_value',
        'status',
    ];
}
