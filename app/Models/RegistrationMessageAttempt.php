<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegistrationMessageAttempt extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function message(): BelongsTo
    {
        return $this->belongsTo(RegistrationMessage::class, 'message_id');
    }

    protected $fillable = ['correlation_id', 'started_at', 'outcome'];
}
