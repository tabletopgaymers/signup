<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WinnerNotification extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'kind', 'request_key', 'actor_id', 'subject', 'html', 'queue_outcome', 'send_state',
        'attempts', 'queued_attempt', 'next_attempt_at', 'claim_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'next_attempt_at' => 'immutable_datetime',
            'claim_expires_at' => 'immutable_datetime',
            'retirement_settled_at' => 'immutable_datetime',
        ];
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(GiveawayWinner::class);
    }

    public function sendAttempts(): HasMany
    {
        return $this->hasMany(WinnerNotificationAttempt::class, 'notification_id');
    }

    public function statusLabel(): string
    {
        return match ($this->send_state) {
            'accepted' => 'Submitted for delivery',
            'sending' => 'Sending',
            'failed' => 'Rejected or retries exhausted · follow-up needed',
            'uncertain' => 'Acceptance uncertain · review before resending',
            default => match (true) {
                $this->queued_attempt !== null && $this->attempts > 0 => 'Retry scheduled',
                $this->queued_attempt !== null => 'Queued',
                $this->attempts > 0 => 'Waiting to queue a retry',
                default => 'Waiting to queue',
            },
        };
    }
}
