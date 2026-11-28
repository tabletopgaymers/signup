<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Registration extends Model
{
    public const SOURCES = [
        'talked-with-volunteer' => 'Talked with Volunteer',
        'information-flier' => 'Information Flier',
        'about-us-card' => 'About Us Card',
        'exhibit-hall-booth' => 'Exhibit Hall Booth',
        'reroll-ticket' => 'Reroll Ticket',
        'sponsor-token' => 'Sponsor Token',
        'donation-box' => 'Donation Box',
        'pin' => 'Pin',
        'social-media' => 'Social Media',
        'other' => 'Other',
    ];

    // The officer list and CSV use the same stable ordering and include repeat submissions.
    #[Scope]
    protected function forOfficerReview(Builder $query): void
    {
        $query->orderByDesc('accepted_at')->orderByDesc('id');
    }

    /** Display the source consistently in the staff table and CSV, including older saved keys. */
    public function sourceLabel(): ?string
    {
        return self::SOURCES[$this->source_key] ?? $this->source_key;
    }

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'submission_attempt_id',
        'first_name',
        'last_name',
        'email',
        'email_key',
        'newsletter',
        'referral_other',
        'referral_other_detail',
        'source_key',
        'source_other_detail',
        'comments',
        'accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'newsletter' => 'boolean',
            'referral_other' => 'boolean',
            'accepted_at' => 'immutable_datetime',
        ];
    }
}
