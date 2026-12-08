<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\RetentionAudit;
use App\Models\WinnerNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RetirementSettlementController extends Controller
{
    public function review(Request $request, Event $event, WinnerNotification $notification): Response
    {
        [$digest, $attempts] = $this->inspect($request, $event, $notification);

        return response()->view('admin.retention.settlement', compact('event', 'notification', 'digest', 'attempts'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, Event $event, WinnerNotification $notification): RedirectResponse
    {
        $input = $request->validate(['review' => ['required', 'string', 'size:64'], 'confirm' => ['accepted']]);

        DB::transaction(function () use ($request, $event, $notification, $input): void {
            $event = Event::lockForUpdate()->findOrFail($event->id);
            $notification = WinnerNotification::lockForUpdate()->findOrFail($notification->id);
            [$digest] = $this->inspect($request, $event, $notification, lock: true);
            if (! hash_equals($digest, $input['review'])) {
                throw ValidationException::withMessages(['review' => 'The notification changed. Open a fresh settlement review.']);
            }

            // This closes only the retirement hold. Keep the provider outcome and the original attempts intact.
            $notification->retirement_settled_at = now('UTC');
            $notification->save();
            RetentionAudit::create([
                'actor_id' => $request->user()->id, 'event_id' => $event->id, 'notification_id' => $notification->id,
                'operation' => 'settle_uncertain', 'record_counts' => ['Notifications' => 1], 'occurred_at' => now('UTC'),
            ]);
        }, attempts: 3);

        return to_route('admin.retirement.select', $event, 303)
            ->with('status', 'The retirement hold was settled. Review and download a fresh selection before removal.');
    }

    /** Inspect the exact uncertain outcome and its attempts. The write path holds the event and notification rows. */
    private function inspect(Request $request, Event $event, WinnerNotification $notification, bool $lock = false): array
    {
        $actor = $request->user()->fresh() ?? abort(403);
        Gate::forUser($actor)->authorize('settleRetirement', [$event, $notification]);
        $attempts = $notification->sendAttempts()->orderBy('attempt_number')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        abort_unless($notification->send_state === 'uncertain' && $notification->retirement_settled_at === null
            && $notification->queued_attempt === null && $notification->claim_expires_at === null
            && $attempts->isNotEmpty() && $attempts->every(fn ($attempt) => $attempt->finished_at !== null), 409);

        return [hash_hmac('sha256', serialize([$actor->id, $event->id, $event->getRawOriginal('retired_at'),
            $notification->getRawOriginal(), $attempts->map(fn ($attempt) => $attempt->getRawOriginal())->all()]), config('app.key')), $attempts];
    }
}
