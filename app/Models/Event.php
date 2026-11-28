<?php

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'name', 'start_date', 'stop_date', 'timezone', 'starts_at', 'ends_at', 'giveaway_enabled',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'giveaway_enabled' => 'boolean',
        ];
    }

    /** Active calendar events include conventions whose giveaways are disabled. */
    #[Scope]
    protected function activeAt(Builder $query, DateTimeInterface|string $instant, bool $column = false): void
    {
        if ($column) {
            $query->whereColumn('starts_at', '<=', $instant)->whereColumn('ends_at', '>', $instant);
        } else {
            // Bind the same microsecond precision used by starts_at, ends_at, and registrations.
            $value = $instant->format('Y-m-d H:i:s.u');
            $query->where('starts_at', '<=', $value)->where('ends_at', '>', $value);
        }
    }

    /** Check an already loaded event after obtaining its row lock. */
    public function acceptsEntriesAt(DateTimeInterface $instant): bool
    {
        return $this->giveaway_enabled && $this->starts_at <= $instant && $this->ends_at > $instant;
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(Registration::class, 'referral_event_id');
    }

    public function giveawayEntries(): HasMany
    {
        return $this->hasMany(GiveawayEntry::class);
    }
}
