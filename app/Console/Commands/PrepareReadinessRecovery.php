<?php

namespace App\Console\Commands;

use App\Actions\RunGiveawayDraw;
use App\Models\Event;
use App\Models\User;
use App\Support\ReadinessTarget;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class PrepareReadinessRecovery extends Command
{
    protected $signature = 'readiness:prepare-recovery
        {--database= : Exact disposable volume schema}
        {--run-tag= : Unique lowercase label for matching the single capture}';

    protected $description = 'Save a synthetic draw without dispatch so the isolated scheduler can recover it';

    public function handle(RunGiveawayDraw $draws): int
    {
        $tag = $this->option('run-tag') ?? '';
        try {
            ReadinessTarget::verify('volume', $this->option('database'));
            ReadinessTarget::verifyWinnerQueue();
            ReadinessTarget::verifyCapture();
            ReadinessTarget::verifyNoOtherWinnerWork();
            if (! ReadinessTarget::validRunTag($tag) || DB::table('jobs')->exists() || DB::table('failed_jobs')->exists()) {
                throw new RuntimeException('Use a unique run tag and empty isolated queues.');
            }
        } catch (RuntimeException $error) {
            $this->error($error instanceof QueryException
                ? 'The connected rehearsal database failed preflight.' : $error->getMessage());

            return self::FAILURE;
        }

        $draw = DB::transaction(function () use ($tag, $draws) {
            $event = Event::where('slug', 'readiness-recovery')->lockForUpdate()->sole();
            $officer = User::where('email', 'readiness-officer@example.test')->sole();
            $entry = $event->giveawayEntries()->with('registration')->sole();
            if ($event->giveawayDraws()->exists() || $entry->registration->email !== ReadinessTarget::RECOVERY_RECIPIENT
                || $entry->registration->newsletter) {
                throw new RuntimeException('Expected exactly the seeded synthetic recovery recipient and an unused event.');
            }

            // Simulate the process stopping after the draw transaction commits, before the controller dispatches.
            return $draws->handle($event, $officer, (string) Str::uuid(), 'final', 1, [
                'subject' => 'Signup readiness '.$tag, 'html' => '<p>Hello [[first-name]] [[last-name]].</p>',
            ]);
        }, attempts: 3);

        $notice = $draw->notifications()->sole();
        $this->line(json_encode([
            'draw_id' => $draw->id, 'notification_id' => $notice->id, 'run_tag' => $tag,
            'dispatch_deadline_utc' => $draw->dispatch_deadline_at->toIso8601ZuluString(),
            'queue' => ReadinessTarget::WINNER_QUEUE, 'expected_capture_recipient' => ReadinessTarget::RECOVERY_RECIPIENT,
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
