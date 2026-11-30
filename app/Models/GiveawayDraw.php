<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class GiveawayDraw extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'event_name', 'officer_id', 'request_id', 'fingerprint', 'kind', 'drawn_at',
        'window_starts_at', 'window_ends_at', 'cutoff_at', 'highest_entry_id',
        'requested_count', 'available_count', 'outcome',
        'message_subject', 'message_html', 'dispatch_deadline_at', 'results_released_at',
    ];

    protected function casts(): array
    {
        return [
            'drawn_at' => 'immutable_datetime',
            'window_starts_at' => 'immutable_datetime',
            'window_ends_at' => 'immutable_datetime',
            'cutoff_at' => 'immutable_datetime',
            'dispatch_deadline_at' => 'immutable_datetime',
            'results_released_at' => 'immutable_datetime',
        ];
    }

    public function resultsAvailable(): bool
    {
        return $this->dispatch_deadline_at !== null && $this->results_released_at !== null;
    }

    public function notifications(): HasManyThrough
    {
        return $this->hasManyThrough(WinnerNotification::class, GiveawayWinner::class, 'draw_id', 'winner_id');
    }

    public function winners(): HasMany
    {
        return $this->hasMany(GiveawayWinner::class, 'draw_id');
    }
}
