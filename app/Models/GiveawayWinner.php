<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GiveawayWinner extends Model
{
    public $timestamps = false;

    protected $fillable = ['event_id', 'entry_id', 'registration_id', 'email_key', 'first_name', 'last_name', 'email'];

    public function draw(): BelongsTo
    {
        return $this->belongsTo(GiveawayDraw::class, 'draw_id');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(WinnerNotification::class, 'winner_id');
    }
}
