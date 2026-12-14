<?php

namespace App\Actions;

use App\Models\Event;
use App\Models\GiveawayDraw;
use App\Models\GiveawayEntry;
use App\Models\GiveawayWinner;
use App\Models\NewsletterSync;
use App\Models\Registration;
use App\Models\RegistrationMessage;
use App\Models\RegistrationMessageAttempt;
use App\Models\RegistrationResponse;
use App\Models\RetentionAudit;
use App\Models\User;
use App\Models\WinnerNotification;
use App\Models\WinnerNotificationAttempt;
use App\Support\RetentionGrant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PruneRecords
{
    public const MAX_REGISTRATIONS = 250;

    /** Preview, CSV and confirmation use the same ordered snapshot of rows and dependencies. */
    public function review(User $actor, array $ids, ?int $eventId): array
    {
        return DB::transaction(fn () => $this->snapshot($actor, $ids, $eventId), attempts: 3);
    }

    public function confirm(User $actor, array $ids, ?int $eventId, string $reviewed): void
    {
        if ($eventId !== null) {
            DB::transaction(function () use ($actor, $ids, $eventId, $reviewed): void {
                $selection = $this->confirmed($actor, $ids, $eventId, $reviewed);
                $event = $selection['event'];
                if ($event->retired_at === null) {
                    $event->retired_at = now('UTC');
                    $event->save();
                    $this->audit($actor, $eventId, 'retire_started', []);
                }
            }, attempts: 3);
        }

        // Retirement commits first. Any active work or changed dependency leaves an independently retired event for fresh review.
        DB::transaction(function () use ($actor, $ids, $eventId, $reviewed): void {
            $selection = $this->confirmed($actor, $ids, $eventId, $reviewed);
            $rows = $selection['rows'];
            if ($selection['blockers'] !== []) {
                $this->reject(implode(' ', $selection['blockers']));
            }

            foreach ($selection['syncChanges'] as [$sync, $replacement, $clearHandled]) {
                if ($replacement === false) {
                    $sync->delete();

                    continue;
                }
                if ($replacement instanceof Registration) {
                    $sync->latest_registration_id = $replacement->id;
                }
                if ($clearHandled) {
                    $sync->handled_registration_id = null;
                }
                $sync->save();
            }

            if ($eventId !== null) {
                $selection['event']->final_draw_id = null;
                $selection['event']->save();
            }
            foreach (['Attempts', 'Notifications', 'Winners', 'Draws', 'Entries', 'Message attempts', 'Messages', 'Responses', 'Registrations'] as $group) {
                foreach ($rows[$group] as $record) {
                    $record->delete();
                }
            }

            $this->audit($actor, $eventId, $eventId === null ? 'prune' : 'retire_removed', array_map(fn ($records) => $records->count(), $rows));
        }, attempts: 3);
    }

    private function confirmed(User $actor, array $ids, ?int $eventId, string $reviewed): array
    {
        $selection = $this->snapshot($actor, $ids, $eventId);
        if (! hash_equals($selection['digest'], $reviewed)) {
            $this->reject('The records changed. Review and download a fresh selection.');
        }

        return $selection;
    }

    private function snapshot(User $actor, array $ids, ?int $eventId): array
    {
        // The calendar lock precedes event locks, as in SaveEvent. Hold the event rows through dependency inspection
        // and deletion so new awards, backfills and follow-ups cannot invalidate the reviewed set.
        DB::table('event_calendar')->where('id', 1)->lockForUpdate()->sole();
        $events = $this->rows(Event::query())->keyBy('id');
        $event = $eventId === null ? null : ($events[$eventId] ?? abort(404));
        $actor = $actor->fresh() ?? abort(403);
        Gate::forUser($actor)->authorize($event === null ? 'prune' : 'retire', $event ?? Registration::class);
        $grant = RetentionGrant::for($actor, $event === null ? 'prune' : 'retire');
        foreach ($ids as $id) {
            abort_unless(RetentionGrant::includes($grant['registrations'], $id), 403);
        }

        $registrations = $this->rows(Registration::whereKey($ids))->keyBy('id');
        if ($registrations->count() !== count($ids)) {
            $this->reject('A selected registration is missing. Review a fresh selection.');
        }

        $responses = $this->rows(RegistrationResponse::whereIn('registration_id', $ids));
        $messages = $this->rows(RegistrationMessage::whereIn('response_id', $responses->modelKeys()));
        $messageAttempts = $this->rows(RegistrationMessageAttempt::whereIn('message_id', $messages->modelKeys()));
        $entries = $this->rows(GiveawayEntry::where(fn ($query) => $query->whereIn('registration_id', $ids)
            ->when($event, fn ($query) => $query->orWhere('event_id', $eventId))));
        $draws = $event === null ? new Collection : $this->rows($event->giveawayDraws()->getQuery());
        $winners = $this->rows(GiveawayWinner::where(fn ($query) => $query->whereIn('registration_id', $ids)
            ->when($event, fn ($query) => $query->orWhere('event_id', $eventId))));
        $notifications = $this->rows(WinnerNotification::whereIn('winner_id', $winners->modelKeys()));
        $attempts = $this->rows(WinnerNotificationAttempt::whereIn('notification_id', $notifications->modelKeys()));
        $syncs = $this->rows(NewsletterSync::where(fn ($query) => $query->whereIn('latest_registration_id', $ids)
            ->orWhereIn('handled_registration_id', $ids)));
        $retained = $this->rows(Registration::whereIn('email_key', $syncs->pluck('email_key')->all())
            ->where('newsletter', true)->whereNotIn('id', $ids));

        $blockers = [];
        if ($responses->contains(fn ($response) => $response->settled_at === null || $response->hero_claim_until !== null
                || in_array($response->hero_state, ['pending', 'waiting', 'held'], true)
                || in_array($response->newsletter_outcome, ['waiting', 'retrying'], true))
            || $messages->contains(fn ($message) => $message->claim_until !== null
                || ! in_array($message->state, ['accepted', 'cancelled'], true))
            || $messageAttempts->contains(fn ($attempt) => $attempt->outcome === 'sending'
                || ($attempt->outcome === 'uncertain' && $attempt->resolved_at === null))) {
            $blockers[] = 'Registration response work is unresolved. Reconcile it before removing the records.';
        }
        if ($event !== null && ($entries->contains(fn ($entry) => $entry->event_id !== $eventId)
            || array_diff($ids, $entries->pluck('registration_id')->all()) !== [])) {
            $this->reject('Retirement may delete only selected registrations linked solely to this giveaway.');
        }
        if ($event === null && $winners->isNotEmpty()) {
            $blockers[] = 'Ordinary pruning preserves existing awards. Use an independently authorized giveaway retirement.';
        }

        $frozen = $event === null ? $this->rows(GiveawayDraw::whereKey($entries->pluck('event_id')->unique()
            ->map(fn ($id) => $events[$id]->final_draw_id)->filter()->values()->all()))->keyBy('event_id') : new Collection;
        foreach ($entries as $entry) {
            $final = $frozen[$entry->event_id] ?? null;
            $registration = $registrations[$entry->registration_id] ?? null;
            if ($final !== null && $entry->id <= $final->highest_entry_id && $entry->entered_at <= $final->cutoff_at
                && $registration->accepted_at >= $final->window_starts_at && $registration->accepted_at < $final->window_ends_at
                && $registration->accepted_at <= $final->cutoff_at) {
                $blockers[] = 'The selection contains an entry in a frozen giveaway pool.';
                break;
            }
        }
        if ($notifications->contains(fn ($notice) => (! in_array($notice->send_state, ['accepted', 'failed'], true)
                && ! ($notice->send_state === 'uncertain' && $notice->retirement_settled_at !== null))
            || $notice->queued_attempt !== null || $notice->claim_expires_at !== null)) {
            $blockers[] = 'Winner work is active or uncertain. Reconcile it before removing the records.';
        }

        [$syncChanges, $newsletterPlan] = $this->newsletterChanges($syncs, $retained, $registrations, $blockers);
        $rows = [
            'Registrations' => $registrations, 'Responses' => $responses, 'Entries' => $entries, 'Draws' => $draws, 'Winners' => $winners,
            'Messages' => $messages, 'Message attempts' => $messageAttempts,
            'Notifications' => $notifications, 'Attempts' => $attempts, 'Newsletter work' => $syncs,
        ];
        // The independent retirement marker can change between confirmation transactions without changing the reviewed data.
        $digest = hash_hmac('sha256', serialize([$actor->id, $ids, $eventId, $event === null ? null : array_diff_key($event->getRawOriginal(), ['retired_at' => true]),
            $newsletterPlan, array_map(fn ($group) => $group->map(fn ($row) => $row->getRawOriginal())->all(), [...$rows, $retained, $frozen])]), config('app.key'));

        return compact('event', 'rows', 'digest', 'syncChanges', 'newsletterPlan') + ['blockers' => array_values(array_unique($blockers))];
    }

    private function newsletterChanges(Collection $syncs, Collection $retained, Collection $selected, array &$blockers): array
    {
        $changes = [];
        $plan = [];
        foreach ($syncs as $sync) {
            $replacement = null;
            $clearHandled = $selected->has($sync->handled_registration_id);
            $blocked = $sync->write_uncertain || $sync->claim_token !== null || $sync->claim_until !== null || $sync->queue_token !== null;
            if ($blocked) {
                $blockers[] = 'Newsletter work is claimed or queued. Resolve it before removing the records.';
            } elseif ($latest = $selected->get($sync->latest_registration_id)) {
                $remaining = $retained->whereStrict('email_key', $sync->email_key)
                    ->sortByDesc(fn (Registration $row) => [$row->accepted_at, $row->id]);
                if ($sync->state === 'complete' || $remaining->isEmpty()) {
                    $replacement = $remaining->first() ?? false;
                } else {
                    $replacement = $remaining->first(fn (Registration $row) => $row->newsletter_target_key === $sync->target_key
                        && [$row->accepted_at, $row->id] > [$latest->accepted_at, $latest->id]);
                    if ($replacement === null) {
                        $blocked = true;
                        $blockers[] = 'Unresolved newsletter work needs settlement or a newer retained opt-in proven to belong to its audience.';
                    }
                }
            }

            $removed = $replacement === false;
            $changes[] = [$sync, $replacement, $clearHandled];
            $plan[] = [
                'work_id' => $sync->id,
                'action' => match (true) {
                    $blocked => 'Hold for settlement',
                    $removed => 'Remove newsletter work',
                    $replacement instanceof Registration && $clearHandled => 'Reassign latest and clear handled reference',
                    $replacement instanceof Registration => 'Reassign latest registration',
                    default => 'Clear handled reference',
                },
                'old_latest_id' => $sync->latest_registration_id,
                'new_latest_id' => $removed ? null : ($replacement?->id ?? $sync->latest_registration_id),
                'old_handled_id' => $sync->handled_registration_id,
                'new_handled_id' => ! $blocked && ($removed || $clearHandled) ? null : $sync->handled_registration_id,
            ];
        }

        return [$changes, $plan];
    }

    private function rows(Builder $query): Collection
    {
        return $query->orderBy($query->getModel()->qualifyColumn('id'))->lockForUpdate()->get();
    }

    private function audit(User $actor, ?int $eventId, string $operation, array $counts): void
    {
        RetentionAudit::create([
            'actor_id' => $actor->id, 'event_id' => $eventId, 'operation' => $operation,
            'record_counts' => $counts, 'occurred_at' => now('UTC'),
        ]);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['selection' => $message]);
    }
}
