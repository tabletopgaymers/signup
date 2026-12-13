<?php

namespace App\Console\Commands;

use App\Actions\SaveEvent;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Support\ReadinessTarget;
use App\Support\StageRehearsal;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class LoadReadinessFixtures extends Command
{
    private const BASELINE_SHA = '8236a0da81750f37a6abbf627c6449f7241bfbb8d812a7c19166183d2fc1d885';

    protected $signature = 'readiness:fixtures {profile : scenarios, volume, or stage}
        {--anchor= : Exact UTC timestamp, YYYY-MM-DDTHH:MM:SSZ}
        {--database= : Exact disposable schema matching the profile}
        {--csv= : Path to the frozen sample-250.csv for volume or Stage}
        {--run-tag= : Explicit Stage fixture run}
        {--reservation= : Exact configured Stage reservation}
        {--apply : Write once to the verified rehearsal schema}';

    protected $description = 'Validate or load the deterministic Signup rehearsal fixtures';

    public function handle(): int
    {
        try {
            $profile = $this->argument('profile');
            $schema = $this->option('database');
            $stage = $profile === 'stage';
            $matchesSchema = $stage ? in_array($schema, StageRehearsal::DATABASES, true)
                : (ReadinessTarget::SCHEMAS[$profile] ?? false) === $schema;
            if (! $matchesSchema) {
                throw new RuntimeException('Choose a rehearsal profile and its exact disposable schema.');
            }
            $run = $this->option('run-tag');
            $reservation = $this->option('reservation');
            if ($stage && (StageRehearsal::run() === null || $run !== StageRehearsal::run() || $reservation !== config('stage-rehearsal.reservation'))) {
                throw new RuntimeException('Stage dry runs and writes require the matching configured run and reservation.');
            }
            $anchor = $this->anchor($this->option('anchor'));
            $baseline = $profile !== 'scenarios' ? $this->baseline($this->option('csv')) : [];
            $scenarios = $this->scenarios();
            $manifest = [
                'profile' => $profile, 'database' => $schema, 'anchor' => $anchor->toIso8601ZuluString(),
                'baseline_sha256' => $baseline === [] ? null : self::BASELINE_SHA,
                'scenario_sha256' => hash_file('sha256', $this->scenarioPath()),
                'run' => $stage ? $run : null,
                'baseline_count' => count($baseline), 'scenario_count' => count($scenarios),
                'expected_main_entries_before_backfill' => count($baseline) + 16,
                'expected_main_unique_before_backfill' => count($baseline) + 14,
                'expected_main_backfill' => ['legacy-setup', 'selected-main'],
                'expected_main_keep_out' => ['legacy-overlap', 'plain-decline', 'selected-other'],
                'expected_latest' => ['repeat@example.test' => 'repeat-latest', 'tie@example.test' => 'tie-latest'],
            ];

            if ($this->option('apply')) {
                if ($stage) {
                    StageRehearsal::verifyFixtureTarget($schema, $run, $reservation);
                } else {
                    ReadinessTarget::verify($profile, $schema);
                }
                if (config('winner-mail.transport') !== 'disabled') {
                    throw new RuntimeException('Keep winner delivery disabled while seeding the fixture.');
                }
                $manifest += $this->load($profile, $anchor, $baseline, $scenarios);
            }

            $this->line(json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (RuntimeException $error) {
            $this->error($error instanceof QueryException
                ? 'The database rejected the fixture operation. Inspect the disposable target.' : $error->getMessage());

            return self::FAILURE;
        }
    }

    private function anchor(?string $value): CarbonImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value) !== 1) {
            throw new RuntimeException('Provide an exact UTC anchor such as 2026-12-08T17:00:00Z.');
        }
        try {
            $anchor = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, 'UTC');
        } catch (InvalidFormatException) {
            throw new RuntimeException('The UTC anchor is not a valid timestamp.');
        }
        if ($anchor->toIso8601ZuluString() !== $value) {
            throw new RuntimeException('The UTC anchor is not a valid timestamp.');
        }

        return $anchor;
    }

    private function baseline(?string $path): array
    {
        if ($path === null || ! is_file($path) || hash_file('sha256', $path) !== self::BASELINE_SHA) {
            throw new RuntimeException('Volume requires the exact frozen sample-250.csv.');
        }
        $rows = $this->csv($path, ['first', 'last', 'email']);
        $addresses = array_map(fn ($row) => $this->emailKey($row['email']), $rows);
        if (count($rows) !== 250 || count(array_unique($addresses)) !== 250) {
            throw new RuntimeException('The volume baseline must contain 250 distinct synthetic addresses.');
        }

        return $rows;
    }

    private function scenarios(): array
    {
        $rows = $this->csv($this->scenarioPath(), ['key', 'first', 'last', 'email', 'seconds_before_anchor',
            'newsletter', 'giveaway', 'selected', 'entry', 'referral', 'source']);
        $cases = array_column($rows, 'key');
        if (count($rows) !== 25 || count(array_unique($cases)) !== count($rows)) {
            throw new RuntimeException('The scenario supplement must contain 25 distinct case keys.');
        }
        foreach ($rows as $row) {
            $this->emailKey($row['email']);
            foreach (['selected', 'entry', 'referral'] as $field) {
                if (! in_array($row[$field], ['', 'main', 'overlap', 'past', 'upcoming', 'recovery'], true)) {
                    throw new RuntimeException('Unknown scenario event key.');
                }
            }
            if (! in_array($row['newsletter'], ['yes', 'no'], true)
                || ! in_array($row['giveaway'], ['', 'yes', 'no'], true)
                || ! array_key_exists($row['source'], Registration::SOURCES)
                || ($row['seconds_before_anchor'] !== 'setup' && ! ctype_digit($row['seconds_before_anchor']))) {
                throw new RuntimeException('Invalid scenario answers or time offset.');
            }
        }

        return $rows;
    }

    private function emailKey(string $email): string
    {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! str_ends_with(strtolower($email), '.test')) {
            throw new RuntimeException('Every participant address must use a reserved .test domain.');
        }

        return Str::lower($email);
    }

    private function scenarioPath(): string
    {
        return database_path('seeders/fixtures/readiness-participants.csv');
    }

    private function csv(string $path, array $columns): array
    {
        $file = fopen($path, 'rb');
        try {
            if (fgetcsv($file, escape: '') !== $columns) {
                throw new RuntimeException('The fixture CSV header is invalid.');
            }
            $rows = [];
            while (($row = fgetcsv($file, escape: '')) !== false) {
                if (count($row) !== count($columns) || in_array(null, $row, true)) {
                    throw new RuntimeException('A fixture CSV row is incomplete.');
                }
                $rows[] = array_combine($columns, $row);
            }

            return $rows;
        } finally {
            fclose($file);
        }
    }

    private function load(string $profile, CarbonImmutable $anchor, array $baseline, array $scenarios): array
    {
        return DB::transaction(function () use ($profile, $anchor, $baseline, $scenarios): array {
            DB::table('event_calendar')->where('id', 1)->lockForUpdate()->sole();
            $stage = $profile === 'stage';
            if ($stage) {
                $this->assertUnusedStageScope();
            } elseif (Event::exists() || Registration::exists() || User::exists()
                || DB::table('jobs')->exists() || DB::table('failed_jobs')->exists()) {
                throw new RuntimeException('The rehearsal fixture loader requires an empty migrated schema.');
            }

            $events = $this->events($anchor, $stage);
            if ($profile !== 'scenarios' && (! $events['main']->acceptsEntriesAt(now('UTC')) || $anchor->isFuture())) {
                throw new RuntimeException('Volume needs an anchor at or before now with the main event open on the real clock.');
            }

            if ($anchor->subSeconds(210) < $events['overlap']->starts_at) {
                throw new RuntimeException('This anchor places the overlap fixture before its local midnight. Use a later time of day.');
            }

            if ($stage && Event::activeAt($events['main']->starts_at->addHours(1))
                ->whereKeyNot($events['main']->id)->exists()) {
                throw new RuntimeException('An existing Stage event overlaps the expected sole-active setup case.');
            }

            $officer = $stage ? null : User::create([
                'name' => 'Readiness fixture officer', 'email' => 'readiness-officer@example.test',
                'microsoft_tenant_id' => '9f21ad5a-fe34-495b-9e5e-8e3666efc756',
                'microsoft_object_id' => '489e8f19-b6a5-4455-b0bf-163d0a815c95',
            ]);
            $stubIds = [];
            foreach ($stage ? [] : ['officer', 'manager'] as $role) {
                $email = 'readiness-fixture-'.$role.'@tabletopgaymers.org';
                $stub = new User(['name' => 'Synthetic '.$role, 'email' => $email, 'microsoft_test_email' => $email]);
                $stub->forceFill(['is_convention_manager' => $role === 'manager'])->save();
                $stubIds[$role] = $stub->id;
            }
            $volumeIds = [];
            foreach ($baseline as $index => $row) {
                $volumeIds['volume-'.$index] = $this->registration('volume-'.$index, $row['first'], $row['last'], $row['email'], $anchor->subMinutes(15),
                    ['newsletter' => false, 'giveaway_answer' => true, 'selected_event_id' => $events['main']->id], $events['main'], $stage)->id;
            }
            $ids = [];
            foreach ($scenarios as $row) {
                $offset = $row['seconds_before_anchor'];
                $accepted = $offset === 'setup' ? $events['main']->starts_at->addHours(1) : $anchor->subSeconds((int) $offset);
                $selected = $row['selected'] === '' ? null : $events[$row['selected']]->id;
                $referral = $row['referral'] === '' ? null : $events[$row['referral']]->id;
                $entry = $row['entry'] === '' ? null : $events[$row['entry']];
                $ids[$row['key']] = $this->registration($row['key'], $row['first'], $row['last'], $row['email'], $accepted, [
                    'newsletter' => $row['newsletter'] === 'yes', 'selected_event_id' => $selected,
                    'referral_event_id' => $referral, 'source_key' => $row['source'],
                    'giveaway_answer' => match ($row['giveaway']) {
                        'yes' => true, 'no' => false, default => null
                    },
                    'comments' => $row['key'] === 'formula-comment' ? "=2+2, \"synthetic\"\nsecond line" : null,
                ], $entry, $stage)->id;
            }
            $this->verifyManifest($events, count($baseline), $stage);
            $ownIds = [...array_values($volumeIds), ...array_values($ids)];

            return [
                'event_ids' => array_map(fn ($event) => $event->id, $events),
                'event_slugs' => array_map(fn ($event) => $event->slug, $events),
                'scenario_registration_ids' => $ids, 'fixture_officer_id' => $officer?->id, 'test_staff_ids' => $stubIds,
                'stage_registration_ids' => $stage ? [...$volumeIds, ...$ids] : [],
                'registration_id_range' => [min($ownIds), max($ownIds)],
            ];
        });
    }

    private function events(CarbonImmutable $anchor, bool $stage): array
    {
        $mainDay = $anchor->setTimezone('America/Chicago')->startOfDay();
        $overlapDay = $anchor->setTimezone('America/New_York')->startOfDay();
        $separateDay = $mainDay->addDays(10);
        $definitions = [
            'main' => [$mainDay->subDay(), $mainDay, 'America/Chicago', true],
            'overlap' => [$overlapDay, $overlapDay, 'America/New_York', false],
            'past' => [$mainDay->subDays(8), $mainDay->subDays(8), 'America/Chicago', false],
            'upcoming' => [$separateDay, $separateDay, 'America/Chicago', false],
            'recovery' => [$mainDay, $mainDay, 'UTC', true],
        ];
        $events = [];
        foreach ($definitions as $key => [$start, $stop, $timezone, $enabled]) {
            // Give the recovery case its own calendar day so it cannot affect the main backfill comparison.
            if ($key === 'recovery') {
                $start = $stop = $mainDay->subDays(3);
            }
            $events[$key] = app(SaveEvent::class)->handle(null, [
                'name' => $stage ? StageRehearsal::slug($key) : 'Readiness '.$key, 'location' => 'Synthetic venue', 'timezone' => $timezone,
                'start_date' => $start->toDateString(), 'stop_date' => $stop->toDateString(), 'giveaway_enabled' => ! $stage && $enabled,
            ]);
            if ($stage && $enabled) {
                // Fresh fixture events have only the explicit seeded entries. The later staff edit exercises real backfill.
                $events[$key]->update(['giveaway_enabled' => true]);
            }
        }

        return $events;
    }

    private function registration(string $key, string $first, string $last, string $email, CarbonImmutable $accepted, array $fields, ?Event $event, bool $stage): Registration
    {
        $accepted = in_array($event?->slug, ['readiness-recovery', $stage ? StageRehearsal::slug('recovery') : null], true) && $event !== null ? $event->starts_at->addHours(12) : $accepted;
        $digest = hash('sha256', 'signup-readiness:'.$key);
        $attempt = substr($digest, 0, 8).'-'.substr($digest, 8, 4).'-4'.substr($digest, 13, 3).'-a'.substr($digest, 17, 3).'-'.substr($digest, 20, 12);
        if ($stage) {
            $attempt = StageRehearsal::attemptId($key);
            $address = StageRehearsal::fixtureEmail($key);
            $email = $email === Str::lower($email) ? $address : strtoupper(strstr($address, '@', true)).'@'.StageRehearsal::domain();
        }
        $registration = Registration::create($fields + [
            'first_name' => $first, 'last_name' => $last, 'email' => $email, 'email_key' => $this->emailKey($email),
            'accepted_at' => $accepted, 'submission_attempt_id' => $attempt,
        ]);
        $event?->giveawayEntries()->create(['registration_id' => $registration->id, 'entered_at' => $accepted, 'retroactive' => false]);

        return $registration;
    }

    private function assertUnusedStageScope(): void
    {
        if (Event::where('slug', 'like', StageRehearsal::slug('').'%')->exists()
            || Registration::whereIn('submission_attempt_id', array_keys(StageRehearsal::fixtureEmails()))
                ->orWhere('email_key', 'like', '%@'.StageRehearsal::domain())->exists()) {
            throw new RuntimeException('The Stage run tag or cohort is already present.');
        }
    }

    private function verifyManifest(array $events, int $baseline, bool $stage): void
    {
        $main = $events['main']->giveawayEntries();
        $unique = $main->with('registration')->get()->pluck('registration.email_key')->unique()->count();
        if ($main->count() !== $baseline + 16 || $unique !== $baseline + 14
            || $events['overlap']->giveawayEntries()->count() !== 1
            || $events['recovery']->giveawayEntries()->count() !== 1 || (! $stage && DB::table('jobs')->exists())) {
            throw new RuntimeException('Fixture totals did not match the expected manifest.');
        }
    }
}
