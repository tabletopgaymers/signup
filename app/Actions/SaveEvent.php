<?php

namespace App\Actions;

use App\Models\Event;
use App\Models\GiveawayEntry;
use App\Models\Registration;
use App\Support\EventWindow;
use App\Support\StageRehearsal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SaveEvent
{
    public function handle(?Event $original, array $input): Event
    {
        $window = EventWindow::fromDates($input['start_date'], $input['stop_date'], $input['timezone']);
        if ($window->start >= $window->end) {
            throw ValidationException::withMessages(['stop_date' => 'The dates must include time in the selected time zone.']);
        }

        return DB::transaction(function () use ($original, $input, $window): Event {
            DB::table('event_calendar')->where('id', 1)->lockForUpdate()->sole();
            $event = $original === null ? new Event : Event::lockForUpdate()->findOrFail($original->id);
            $editedAt = now('UTC');
            $enabled = (bool) $input['giveaway_enabled'];
            $backfill = $event->retired_at === null && $enabled && (! $event->giveaway_enabled || $window->start < $event->starts_at);

            if (! $event->exists) {
                $event->slug = $this->nextSlug($input['name']);
            }
            if (StageRehearsal::run() !== null && ! StageRehearsal::owns($event)) {
                throw ValidationException::withMessages(['name' => 'Only events belonging to this Stage rehearsal can be created or edited.']);
            }
            $event->fill([...$input, 'starts_at' => $window->start, 'ends_at' => $window->end])->save();

            if ($backfill && $event->final_draw_id === null) {
                $this->backfill($event, $editedAt);
            }

            return $event;
        }, attempts: 3);
    }

    private function nextSlug(string $name): string
    {
        $base = substr(Str::slug($name), 0, 135) ?: 'event';
        if (StageRehearsal::run() !== null && str_starts_with($name, $prefix = StageRehearsal::slug(''))) {
            $base = $prefix.(Str::slug(substr($name, strlen($prefix))) ?: 'event');
            $base = substr($base, 0, 135);
        }
        $slug = $base;
        for ($suffix = 2; Event::where('slug', $slug)->exists(); $suffix++) {
            $slug = $base.'-'.$suffix;
        }

        return $slug;
    }

    private function backfill(Event $event, CarbonInterface $editedAt): void
    {
        // This set-based insert uses the revised calendar while both the calendar and target rows are locked.
        $stageFixture = app()->environment('stage') && (StageRehearsal::run() !== null || str_starts_with($event->slug, 'rehearsal-'));
        if ($stageFixture && ! StageRehearsal::owns($event)) {
            throw ValidationException::withMessages(['giveaway_enabled' => 'Backfill requires the matching Stage rehearsal run.']);
        }

        $otherActiveEvent = Event::activeAt('registrations.accepted_at', column: true)
            ->whereKeyNot($event->id)->selectRaw('1');
        $eligible = Registration::where('accepted_at', '>=', $event->starts_at->format('Y-m-d H:i:s.u'))
            ->where('accepted_at', '<', $event->ends_at->format('Y-m-d H:i:s.u'))
            ->where('accepted_at', '<=', $editedAt->format('Y-m-d H:i:s.u'))
            ->where(fn (Builder $query) => $query->whereNull('giveaway_answer')->orWhere('giveaway_answer', true))
            ->where(fn (Builder $query) => $query->where('selected_event_id', $event->id)
                ->orWhere(fn (Builder $unassigned) => $unassigned->whereNull('selected_event_id')
                    ->whereNotExists($otherActiveEvent->toBase())))
            ->when($stageFixture, fn (Builder $query) => $query->whereKey(StageRehearsal::backfillRegistrationIds()))
            ->whereDoesntHave('giveawayEntries', fn (Builder $query) => $query->where('event_id', $event->id))
            ->selectRaw('?, registrations.id, ?, ?', [$event->id, $editedAt->format('Y-m-d H:i:s.u'), true]);

        GiveawayEntry::query()->insertUsing(['event_id', 'registration_id', 'entered_at', 'retroactive'], $eligible->toBase());
    }
}
