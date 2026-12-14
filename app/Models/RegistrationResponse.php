<?php

namespace App\Models;

use App\Jobs\ResolveHeroRegistration;
use App\Jobs\SendRegistrationMessage;
use App\Services\HeroClient;
use App\Services\RegistrationMail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class RegistrationResponse extends Model
{
    public const LOCAL_HERO = 'https://tg-hero.test';

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $hidden = ['hero_payload', 'hero_request_id', 'hero_result'];

    protected function casts(): array
    {
        return [
            'hero_payload' => 'encrypted:array',
            'hero_result' => 'encrypted:array',
            'hero_deadline' => 'immutable_datetime',
            'hero_due_at' => 'immutable_datetime',
            'hero_claim_until' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
        ];
    }

    /** Pin enrollment to the environment, never to an arbitrary runtime URL or transport. */
    public static function heroTarget(): ?string
    {
        return match (app()->environment()) {
            'local', 'testing' => self::LOCAL_HERO,
            'production' => 'https://hero.tabletopgaymers.org',
            default => null,
        };
    }

    public static function mailTransport(): ?string
    {
        return match (app()->environment()) {
            'local', 'testing' => 'smtp',
            'production' => 'graph',
            default => null,
        };
    }

    /** Enroll durably even if a worker cannot currently reach its pinned providers. */
    public static function workEnabled(): bool
    {
        if (RegistrationMail::enrolled()) {
            return true;
        }

        return app()->environment('local', 'testing') && config('services.hero.work_enabled') === true
            && config('services.hero.capture_enabled') === false
            && config('services.registration_mail.transport') === 'smtp' && app(HeroClient::class)->ready();
    }

    /** Both modes use the private receipt flow. Only explicit Hero work may enqueue. */
    public static function captureEnabled(): bool
    {
        return self::workEnabled() || (app()->environment('local', 'testing') && config('services.hero.capture_enabled') === true);
    }

    /** SubmitRegistration holds the selected event or calendar lock. No delivery is scheduled for local captures. */
    public static function capture(Registration $registration, ?Event $giveaway, bool $heroEntry): void
    {
        if (! self::captureEnabled()) {
            return;
        }

        $event = $heroEntry ? null : ($giveaway ?? self::attribution($registration));
        $response = new self;
        $response->hero_request_id = (string) Str::uuid();
        $response->origin = app()->environment();
        $response->hero_target = self::heroTarget();
        $response->transport = self::workEnabled() ? self::mailTransport() : 'capture-only';
        $response->hero_event_id = $event?->id ?? 0;
        $response->hero_payload = [
            'email_address' => $registration->email,
            'first_name' => $registration->first_name,
            'last_name' => $registration->last_name,
            'event_id' => $response->hero_event_id,
            'event_name' => $event?->name ?? 'Ribbon registration',
            'accepted_at' => $registration->accepted_at->toISOString(),
            'dry_run' => false,
        ];
        // No consent means no section. A disabled or unconfigured provider earns no retry promise.
        $response->newsletter_outcome = $registration->newsletter ? 'held' : null;
        $response->giveaway_event_id = $giveaway?->id;
        $response->giveaway_event_name = $giveaway?->name;
        if ($response->transport === 'capture-only') {
            $response->settled_at = $registration->accepted_at;
        } else {
            $response->hero_state = 'pending';
            $response->hero_deadline = $registration->accepted_at->addHours(24);
        }
        $registration->response()->save($response);
        $registration->setRelation('response', $response);
        if ($response->hero_state === 'pending') {
            ResolveHeroRegistration::enqueue($response);
            if (RegistrationMail::enrolled()) {
                RegistrationMessage::create(['response_id' => $response->id, 'kind' => 'receipt']);
                SendRegistrationMessage::wake($response->id, $registration->accepted_at->addMinutes(5));
            }
        }
    }

    /** A reviewed hold permits one replay. Reserve time for the HTTP timeout before seven days from acceptance. */
    public function retryAvailable(): bool
    {
        $now = now('UTC');

        return $this->hero_state === 'held' && $this->hero_retry_by === null && $this->settled_at === null
            && $this->hero_claim_until === null && $this->getRawOriginal('hero_result') === null
            && $this->hero_deadline !== null && $now >= $this->hero_deadline
            && $now->copy()->addSeconds(10) < $this->hero_deadline->addDays(6)
            && $this->hero_due_at <= $now && in_array($this->hero_error, [
                'deadline', 'connection_failure', 'rate_limited', 'temporarily_unavailable', 'reconciliation_required',
            ], true) && self::workEnabled() && app(HeroClient::class)->ready($this);
    }

    private static function attribution(Registration $registration): ?Event
    {
        $active = Event::activeAt($registration->accepted_at)->whereNull('retired_at');
        if ($registration->referral_event_id !== null) {
            $referral = (clone $active)->find($registration->referral_event_id);
            if ($referral !== null) {
                return $referral;
            }
        }

        $events = $active->limit(2)->get();

        return $events->count() === 1 ? $events->first() : null;
    }
}
