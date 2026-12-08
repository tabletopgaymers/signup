<?php

namespace App\Actions;

use App\Models\Event;
use App\Models\GiveawayDraw;
use App\Models\User;
use App\Services\WinnerMail;
use App\Support\StageRehearsal;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Random\Engine\Secure;
use Random\Randomizer;

class RunGiveawayDraw
{
    /** Bind the confirmed inputs to this officer and event for idempotent replay. */
    public static function fingerprint(Event $event, User $officer, string $kind, int $count, ?array $message = null): string
    {
        $inputs = [$event->id, $officer->id, $kind, $count];
        if ($message !== null) {
            $inputs[] = hash('sha256', strlen($message['subject']).':'.$message['subject'].$message['html']);
        }

        return hash('sha256', implode(':', $inputs));
    }

    public function handle(Event $event, User $officer, string $requestId, string $kind, int $count, ?array $message = null): GiveawayDraw
    {
        $fingerprint = self::fingerprint($event, $officer, $kind, $count, $message);

        try {
            return DB::transaction(function () use ($event, $officer, $requestId, $kind, $count, $message, $fingerprint): GiveawayDraw {
                // Entry acceptance and event edits must finish before this draw reads any eligibility data.
                $event = Event::lockForUpdate()->findOrFail($event->id);
                if (StageRehearsal::run() !== null && ! StageRehearsal::owns($event)) {
                    throw ValidationException::withMessages(['kind' => 'This event is outside the current Stage rehearsal.']);
                }
                $saved = GiveawayDraw::where('request_id', $requestId)->first();
                if ($saved !== null) {
                    return $this->replay($saved, $fingerprint);
                }

                if (! in_array($kind, $event->availableDrawKinds(), true)) {
                    throw ValidationException::withMessages(['kind' => 'That draw is no longer available for this giveaway.']);
                }

                $stageCapture = StageRehearsal::captureRequested();
                $notificationsEnabled = WinnerMail::enabled();
                if ($stageCapture && (! $notificationsEnabled || ! StageRehearsal::allowsEvent($event))) {
                    throw ValidationException::withMessages(['kind' => 'This event is outside the verified Stage capture run.']);
                }

                if ($notificationsEnabled !== ($message !== null)) {
                    throw ValidationException::withMessages(['kind' => 'The notification settings changed. Review a new draw request.']);
                }

                $drawnAt = now('UTC');
                $final = $kind === 'supplemental' ? $event->finalDraw : null;
                $start = $final?->window_starts_at ?? $event->starts_at;
                $end = $final?->window_ends_at ?? $event->ends_at;
                $cutoff = $final?->cutoff_at ?? $drawnAt;

                $pool = DB::table('giveaway_entries as entries')
                    ->join('registrations', 'registrations.id', '=', 'entries.registration_id')
                    ->where('entries.event_id', $event->id)
                    ->where('entries.entered_at', '<=', $this->utcValue($cutoff))
                    ->where('registrations.accepted_at', '>=', $this->utcValue($start))
                    ->where('registrations.accepted_at', '<', $this->utcValue($end))
                    ->where('registrations.accepted_at', '<=', $this->utcValue($cutoff));

                // Bound the frozen pool by ID as well as time, including when writes have the same timestamp.
                $highestEntryId = $final?->highest_entry_id ?? (int) $pool->max('entries.id');
                // Rank each address only within the eligible entries. Registration ID breaks equal acceptance times.
                $ranked = $pool->where('entries.id', '<=', $highestEntryId)
                    ->whereNotExists(DB::table('giveaway_winners as winners')->selectRaw('1')
                        ->whereColumn('winners.event_id', 'entries.event_id')
                        ->whereColumn('winners.email_key', 'registrations.email_key'))
                    ->select('entries.event_id', 'entries.id as entry_id', 'registrations.id as registration_id',
                        'registrations.email_key', 'registrations.first_name', 'registrations.last_name', 'registrations.email', 'registrations.submission_attempt_id')
                    ->selectRaw('ROW_NUMBER() OVER (PARTITION BY registrations.email_key ORDER BY registrations.accepted_at DESC, registrations.id DESC) AS email_rank');
                $candidates = DB::query()->fromSub($ranked, 'ranked')
                    ->where('email_rank', 1)->get()->all();

                if ($stageCapture) {
                    $assigned = StageRehearsal::captureEmails();
                    foreach ($candidates as $candidate) {
                        if ($assigned === null || ! StageRehearsal::permitsRecipient($candidate->email, $candidate->submission_attempt_id, $assigned)) {
                            throw ValidationException::withMessages(['kind' => 'The Stage draw contains a recipient outside this rehearsal run.']);
                        }
                    }
                }

                $draw = $event->giveawayDraws()->create([
                    'event_name' => $event->name,
                    'officer_id' => $officer->id,
                    'request_id' => $requestId,
                    'fingerprint' => $fingerprint,
                    'kind' => $kind,
                    'drawn_at' => $drawnAt,
                    'window_starts_at' => $start,
                    'window_ends_at' => $end,
                    'cutoff_at' => $cutoff,
                    'highest_entry_id' => $highestEntryId,
                    'requested_count' => $count,
                    'available_count' => count($candidates),
                    'outcome' => count($candidates) >= $count ? 'completed' : 'insufficient',
                ]);

                if ($draw->outcome === 'completed') {
                    $keys = (new Randomizer(new Secure))->pickArrayKeys($candidates, $count);
                    if ($message !== null) {
                        $draw->forceFill([
                            'message_subject' => $message['subject'],
                            'message_html' => $message['html'],
                            'dispatch_deadline_at' => now('UTC')->addSeconds(10),
                        ])->save();
                    }
                    foreach ($keys as $key) {
                        $winner = $draw->winners()->create((array) $candidates[$key]);
                        if ($message !== null) {
                            $winner->notifications()->create(['kind' => 'initial', 'request_key' => 'initial']);
                        }
                    }
                    if ($kind === 'final') {
                        $event->final_draw_id = $draw->id;
                        $event->save();
                    }
                }

                return $draw;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            // A request ID can also collide across two different event locks. Check after rollback.
            $saved = GiveawayDraw::where('request_id', $requestId)->first();
            if ($saved === null) {
                throw $exception;
            }

            return $this->replay($saved, $fingerprint);
        }
    }

    private function replay(GiveawayDraw $saved, string $fingerprint): GiveawayDraw
    {
        if (! hash_equals($saved->fingerprint, $fingerprint)) {
            throw ValidationException::withMessages(['kind' => 'These inputs changed. Review them to start a new draw request.']);
        }

        return $saved;
    }

    private function utcValue(CarbonInterface $instant): string
    {
        return $instant->format('Y-m-d H:i:s.u');
    }
}
