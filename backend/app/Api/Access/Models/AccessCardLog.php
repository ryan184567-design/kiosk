<?php

namespace App\Api\Access\Models;

use Illuminate\Database\Eloquent\Model;

class AccessCardLog extends Model
{
    protected $connection = 'site_current';

    protected $table = 'access_card_logs';

    protected $fillable = [
        'id',
        'card_number',
        'guest_applies_id',
        'remark',
    ];
}
