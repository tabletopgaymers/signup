<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WinnerMessageTemplate extends Model
{
    protected $fillable = ['id', 'subject', 'html', 'editor_id'];

    /** The default is used until a manager first saves the singleton template. */
    public static function stock(): self
    {
        return self::find(1) ?? new self([
            'subject' => 'You won the [[event-name]] giveaway',
            'html' => '<p>Hi [[first-name]],</p><p>You won the Tabletop Gaymers giveaway at [[event-name]]. Please reply to this email for pickup instructions.</p><p>Tabletop Gaymers</p>',
        ]);
    }
}
