<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RegistrationMessage extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'fallback' => 'boolean',
            'link_held' => 'boolean',
            'due_at' => 'immutable_datetime',
            'claim_until' => 'immutable_datetime',
            'check_after' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
        ];
    }

    public function response(): BelongsTo
    {
        return $this->belongsTo(RegistrationResponse::class, 'response_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(RegistrationMessageAttempt::class, 'message_id');
    }
}
