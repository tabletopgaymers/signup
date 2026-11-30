<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WinnerNotificationAttempt extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'attempt_number', 'claimed_at', 'expires_at', 'finished_at', 'outcome', 'provider_status', 'correlation_id',
    ];
}
