<?php

namespace App\Support;

use App\Models\Event;
use App\Models\GiveawayWinner;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class StageRehearsal
{
    public const DATABASES = ['deploy_signup_stage', 'signup_stage'];

    public static function run(): ?string
    {
        $run = config('stage-rehearsal.run');
        $reservation = config('stage-rehearsal.reservation');

        return app()->environment('stage') && ! self::hasPreparation() && is_string($run) && preg_match('/\A[a-z][a-z0-9-]{0,31}\z/', $run)
            && is_string($reservation) && preg_match('/\A[A-Za-z0-9_-]{8,96}\z/', $reservation) ? $run : null;
    }

    public static function captureRequested(): bool
    {
        return app()->environment('stage') && ! self::hasPreparation() && config('stage-rehearsal.capture_enabled') === true;
    }

    /** A preparation marker takes rehearsal offline even when malformed or newer than the Laravel config cache. */
    private static function hasPreparation(): bool
    {
        foreach ([config('release.preparation_id'), Env::getRepository()->get('APP_PREPARATION_ID')] as $value) {
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /** Reserve the batch addresses until this run and reservation are retired, including during capture. */
    public static function reservedBrowserCase(mixed $email): ?int
    {
        if (self::run() !== 'signup-dec08-live'
            || config('stage-rehearsal.reservation') !== 'b66a1b46e7b09fd4addc16a9aa0fd0c9'
            || ! is_string($email)
            || ! preg_match('/\Abrowser-(0[1-9]|[12][0-9]|3[0-6])@signup-dec08-live\.signup-rehearsal\.test\z/', Str::lower($email), $parts)) {
            return null;
        }

        return (int) $parts[1];
    }

    /** Only the fixed administrator with the matching visible marker may use a reserved batch address. */
    public static function ownsBrowserCase(?User $officer, int $case, mixed $comments): bool
    {
        return $officer?->isFixedAdministrator() === true && $comments === sprintf('signup-dec08-live-browser-%02d', $case);
    }

    /** The exception also requires a canonical address and the rehearsed provider settings. */
    public static function skipsBrowserTurnstile(?User $officer, mixed $email, mixed $comments): bool
    {
        if (config('stage-rehearsal.browser_turnstile_bypass') !== true) {
            return false;
        }

        $case = self::reservedBrowserCase($email);

        return $case !== null && $case >= 3 && $email === Str::lower($email) && self::ownsBrowserCase($officer, $case, $comments)
            && config('services.turnstile.test_mode') === false
            && config('services.mailchimp.enabled') !== true
            && config('winner-mail.transport') === 'disabled' && ! self::captureRequested();
    }

    public static function domain(): string
    {
        return self::requiredRun().'.signup-rehearsal.test';
    }

    public static function slug(string $key): string
    {
        return 'rehearsal-'.self::requiredRun().'-'.$key;
    }

    public static function owns(Event $event): bool
    {
        if (self::run() === null) {
            return false;
        }

        // A prefix alone can also match a different run whose tag extends this one.
        return in_array($event->slug, array_map(self::slug(...), ['main', 'overlap', 'past', 'upcoming', 'recovery', 'browser']), true);
    }

    public static function captureEventIds(): array
    {
        $value = config('stage-rehearsal.capture_event_ids');
        if (! is_string($value) || ! preg_match('/\A[1-9][0-9]*(?:,[1-9][0-9]*)*\z/', $value)) {
            return [];
        }

        $values = explode(',', $value);
        $ids = array_map('intval', $values);

        return array_map('strval', $ids) === $values && count(array_unique($ids)) === count($ids) ? $ids : [];
    }

    public static function allowsEvent(Event $event): bool
    {
        return self::owns($event) && in_array($event->id, self::captureEventIds(), true);
    }

    /** The fixture uses full deterministic attempt IDs as the exact backfill allowlist. */
    public static function fixtureEmails(): array
    {
        $cases = array_map(fn (int $index) => 'volume-'.$index, range(0, 249));
        $scenario = fopen(database_path('seeders/fixtures/readiness-participants.csv'), 'rb');
        try {
            fgetcsv($scenario, escape: '');
            while (($row = fgetcsv($scenario, escape: '')) !== false) {
                $cases[] = $row[0];
            }
        } finally {
            fclose($scenario);
        }

        $emails = [];
        foreach ($cases as $case) {
            $emails[self::attemptId($case)] = self::fixtureEmail($case);
        }

        return $emails;
    }

    public static function attemptId(string $case): string
    {
        $digest = hash('sha256', 'signup-stage:'.config('stage-rehearsal.reservation').':'.self::requiredRun().':'.$case);

        return substr($digest, 0, 8).'-'.substr($digest, 8, 4).'-4'.substr($digest, 13, 3).'-a'.substr($digest, 17, 3).'-'.substr($digest, 20, 12);
    }

    public static function fixtureEmail(string $case): string
    {
        $group = match ($case) {
            'repeat-original', 'repeat-latest', 'repeat-other' => 'repeat',
            'tie-original', 'tie-latest' => 'tie',
            default => $case,
        };

        return $group.'@'.self::domain();
    }

    /** A nonempty browser ledger must bind all 36 verified attempts exactly once. It never enables backfill. */
    public static function captureBrowserEmails(): ?array
    {
        $value = config('stage-rehearsal.capture_browser_attempts');
        if ($value === '') {
            return [];
        }
        if (! is_string($value)) {
            return null;
        }

        $emails = [];
        foreach (explode(',', $value) as $assignment) {
            if (! preg_match('/\A(0[1-9]|[12][0-9]|3[0-6])=([0-9a-f-]{36})\z/', $assignment, $parts)
                || ! Str::isUuid($parts[2]) || isset($emails[$parts[2]])) {
                return null;
            }
            $emails[$parts[2]] = 'browser-'.$parts[1].'@'.self::domain();
        }

        return count($emails) === 36 && count(array_unique($emails)) === 36 ? $emails : null;
    }

    /** Fixture and verified browser attempts are separate cohorts, with no shared attempt IDs. */
    public static function captureEmails(): ?array
    {
        $browser = self::captureBrowserEmails();
        $fixture = self::fixtureEmails();

        return $browser !== null && array_intersect_key($browser, $fixture) === [] ? $fixture + $browser : null;
    }

    public static function permitsRecipient(string $email, string $attempt, array $assigned): bool
    {
        return isset($assigned[$attempt]) && hash_equals($assigned[$attempt], Str::lower($email));
    }

    /** Match each fixture attempt to its assigned address while the calendar lock is held. */
    public static function backfillRegistrationIds(): array
    {
        $assigned = self::fixtureEmails();

        return Registration::whereIn('submission_attempt_id', array_keys($assigned))->orderBy('id')->lockForUpdate()
            ->get(['id', 'email', 'submission_attempt_id'])
            ->filter(fn (Registration $row) => hash_equals($assigned[$row->submission_attempt_id], Str::lower($row->email)))
            ->modelKeys();
    }

    public static function allowsWinner(GiveawayWinner $winner): bool
    {
        if (self::run() === null) {
            return false;
        }
        $event = Event::query()->useWritePdo()->find($winner->event_id);
        $registration = Registration::query()->useWritePdo()->find($winner->registration_id);
        $assigned = self::captureEmails();

        return $assigned !== null && $event !== null && self::allowsEvent($event) && $registration !== null
            && hash_equals($registration->email, $winner->email)
            && self::permitsRecipient($winner->email, $registration->submission_attempt_id, $assigned);
    }

    public static function verifyFixtureTarget(?string $database, ?string $run, ?string $reservation): void
    {
        if (self::run() === null || ! hash_equals(self::requiredRun(), (string) $run)
            || ! hash_equals((string) config('stage-rehearsal.reservation'), (string) $reservation)
            || ! in_array($database, self::DATABASES, true) || config('services.mailchimp.enabled') === true
            || config('winner-mail.transport') !== 'disabled' || self::captureRequested()) {
            throw new RuntimeException('Stage fixture settings, reservation, or disabled provider gate did not match.');
        }
        if (DB::connection()->getDatabaseName() !== $database || ! app(self::class)->connectedStageWriter(DB::connection())) {
            throw new RuntimeException('The configured and connected Stage writer must both match the requested rehearsal database.');
        }
    }

    /** Query the held writer connection directly so a read replica cannot satisfy the schema check. */
    public function connectedStageWriter(Connection $writer): bool
    {
        $database = $writer->getDatabaseName();

        return in_array($writer->getDriverName(), ['mariadb', 'mysql'], true)
            && in_array($database, self::DATABASES, true)
            && $writer->selectOne('select database() as active_schema', [], false)?->active_schema === $database;
    }

    private static function requiredRun(): string
    {
        return self::run() ?? throw new RuntimeException('A valid Stage rehearsal run and reservation are required.');
    }
}
