<?php

namespace App\Api\Guest\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class GuestKioskReconnect extends Model
{
    use SoftDeletes;

    /** 事件類型 event_type：0=新增預約單, 1=入場, 2=離場 */
    public const TYPE_CREATE = 0;
    public const TYPE_CHECK_IN = 1;
    public const TYPE_CHECK_OUT = 2;

    /** 更新狀態 status: 0=未更新, 1=已更新, 2=更新失敗 */
    public const STATUS_WAIT = 0;
    public const STATUS_UPDATE = 1;
    public const STATUS_FAILED = 2;

    protected $connection = 'site_current';

    protected $table = 'guest_kiosk_reconnect';

    protected $fillable = [
        'kiosk_id',
        'reservation_id',
        'event_type',
        'event_time',
        'json_file',
        'status',
    ];
}
