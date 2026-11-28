<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GiveawayDraw extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'event_name', 'officer_id', 'request_id', 'fingerprint', 'kind', 'drawn_at',
        'window_starts_at', 'window_ends_at', 'cutoff_at', 'highest_entry_id',
        'requested_count', 'available_count', 'outcome',
    ];

    protected function casts(): array
    {
        return [
            'drawn_at' => 'immutable_datetime',
            'window_starts_at' => 'immutable_datetime',
            'window_ends_at' => 'immutable_datetime',
            'cutoff_at' => 'immutable_datetime',
        ];
    }

    public function winners(): HasMany
    {
        return $this->hasMany(GiveawayWinner::class, 'draw_id');
    }
}
