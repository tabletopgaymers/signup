<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GiveawayWinner extends Model
{
    public $timestamps = false;

    protected $fillable = ['event_id', 'entry_id', 'registration_id', 'email_key', 'first_name', 'last_name', 'email'];
}
