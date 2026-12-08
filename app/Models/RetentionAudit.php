<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RetentionAudit extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['actor_id', 'event_id', 'operation', 'notification_id', 'record_counts', 'occurred_at'];

    protected function casts(): array
    {
        return ['record_counts' => 'array', 'occurred_at' => 'immutable_datetime'];
    }
}
