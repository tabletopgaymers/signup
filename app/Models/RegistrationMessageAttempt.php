<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RegistrationMessageAttempt extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['correlation_id', 'started_at', 'outcome'];
}
