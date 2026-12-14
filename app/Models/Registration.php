<?php

namespace App\Models;

use App\Services\MailchimpAudience;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Registration extends Model
{
    public const SOURCES = [
        'volunteer' => 'Talked with Volunteer',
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
        $query->addSelect(['referral_event_name' => Event::select('name')->whereColumn('events.id', 'registrations.referral_event_id')])
            ->orderByDesc('accepted_at')->orderByDesc('id');
    }

    /** Display the source consistently in the staff table and CSV, including older saved keys. */
    public function sourceLabel(): ?string
    {
        return self::SOURCES[self::currentSourceKey($this->source_key)] ?? $this->source_key;
    }

    /** Keep already printed volunteer links and older saved values compatible with the canonical key. */
    public static function currentSourceKey(mixed $source): ?string
    {
        return $source === 'talked-with-volunteer' ? 'volunteer' : (is_string($source) ? $source : null);
    }

    /** A stored outage is not a promise if the target or retry schedule changed before rendering. */
    public function newsletterInstruction(): ?string
    {
        if (! $this->newsletter) {
            return null;
        }
        $outcome = $this->response?->newsletter_outcome;
        if ($outcome !== 'retrying') {
            return $outcome ?? 'held';
        }

        return config('services.mailchimp.enabled') === true && $this->newsletter_target_key !== null
            && $this->newsletter_target_key === MailchimpAudience::targetKey()
            && NewsletterSync::localOrigin()->where('email_key', $this->email_key)
                ->where('target_key', $this->newsletter_target_key)->where('state', 'pending')
                ->whereNotNull('next_attempt_at')->exists() ? 'retrying' : 'held';
    }

    public function response(): HasOne
    {
        return $this->hasOne(RegistrationResponse::class);
    }

    public function referralEvent(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function selectedEvent(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function giveawayEntries(): HasMany
    {
        return $this->hasMany(GiveawayEntry::class);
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
        'referral_event_id',
        'selected_event_id',
        'giveaway_answer',
        'source_key',
        'source_other_detail',
        'comments',
        'accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'newsletter' => 'boolean',
            'confirmation_requested' => 'boolean',
            'referral_other' => 'boolean',
            'giveaway_answer' => 'boolean',
            'accepted_at' => 'immutable_datetime',
        ];
    }
}
