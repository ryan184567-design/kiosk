<?php

namespace App\Api\Access\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccessCard extends Model
{
    use SoftDeletes;

    /** 使用狀態 status：0=未使用, 1=使用中 */
    public const STATUS_FREE = 0;
    public const STATUS_USED = 1;
    protected $connection = 'site_current';

    protected $table = 'access_cards';

    protected $fillable = [
        'id',
        'card_number',
        'access_number',
        'guest_applies_id',
        'reservation_id',
        'status',
        'person_id',
        'reserve_date',
    ];

}


