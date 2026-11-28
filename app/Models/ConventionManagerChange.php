<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConventionManagerChange extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['target_user_id', 'acting_user_id', 'granted', 'changed_at'];

    protected function casts(): array
    {
        return ['granted' => 'boolean', 'changed_at' => 'immutable_datetime'];
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acting_user_id');
    }
}
