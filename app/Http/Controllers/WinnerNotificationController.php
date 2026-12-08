<?php

namespace App\Http\Controllers;

use App\Actions\DispatchWinnerNotifications;
use App\Models\Event;
use App\Models\GiveawayDraw;
use App\Models\GiveawayWinner;
use App\Services\WinnerMail;
use App\Services\WinnerMessage;
use App\Support\Csv;
use App\Support\StageRehearsal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WinnerNotificationController extends Controller
{
    public function show(Event $event, GiveawayDraw $draw): Response
    {
        abort_unless($draw->event_id === $event->id, 404);

        return $this->privateView('admin.winner-notifications.status', [
            'event' => $event,
            'draw' => $draw,
            'winners' => ! $draw->resultsAvailable() ? collect() : $draw->winners()->with('notifications')
                ->orderBy('last_name')->orderBy('first_name')->orderBy('id')->paginate(25),
            'canSend' => $event->retired_at === null && WinnerMail::enabled(),
        ]);
    }

    public function print(Event $event, GiveawayDraw $draw): Response
    {
        $this->requireReleased($event, $draw);

        return $this->privateView('admin.winner-notifications.pickup', [
            'event' => $event,
            'draw' => $draw,
            'winners' => $draw->winners()->orderBy('last_name')->orderBy('first_name')->orderBy('id')->cursor(),
        ]);
    }

    public function export(Event $event, GiveawayDraw $draw): StreamedResponse
    {
        $this->requireReleased($event, $draw);

        return response()->streamDownload(function () use ($draw): void {
            $file = fopen('php://output', 'wb');
            try {
                fputcsv($file, ['Last name', 'First name', 'Email', 'Notes'], escape: '', eol: "\r\n");
                foreach ($draw->winners()->orderBy('last_name')->orderBy('first_name')->orderBy('id')->cursor() as $winner) {
                    fputcsv($file, [
                        Csv::spreadsheetText($winner->last_name),
                        Csv::spreadsheetText($winner->first_name),
                        Csv::spreadsheetText($winner->email),
                        '',
                    ], escape: '', eol: "\r\n");
                }
            } finally {
                fclose($file);
            }
        }, 'pickup-'.$draw->id.'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function editFollowUp(Event $event, GiveawayDraw $draw, GiveawayWinner $winner): Response
    {
        $this->requireWinner($event, $draw, $winner);

        return $this->privateView('admin.winner-notifications.follow-up', [
            'event' => $event,
            'draw' => $draw,
            'winner' => $winner,
            'requestId' => (string) Str::uuid(),
        ]);
    }

    public function storeFollowUp(Request $request, Event $event, GiveawayDraw $draw, GiveawayWinner $winner, WinnerMessage $messages, DispatchWinnerNotifications $dispatch): RedirectResponse
    {
        $this->requireWinner($event, $draw, $winner);
        $input = $request->validate(['request_key' => ['required', 'uuid']]);
        $message = $messages->fromRequest($request);
        $notification = DB::transaction(function () use ($event, $draw, $winner, $request, $input, $message) {
            // Retirement and follow-up creation use the same event lock.
            $locked = Event::lockForUpdate()->findOrFail($event->id);
            $this->requireWinner($locked, $draw, $winner);
            $notification = $winner->notifications()->firstOrCreate(['request_key' => $input['request_key']], $message + [
                'kind' => 'follow-up',
                'actor_id' => $request->user()->id,
            ]);
            if ($notification->actor_id !== $request->user()->id || $notification->subject !== $message['subject'] || $notification->html !== $message['html']) {
                throw ValidationException::withMessages(['subject' => 'This follow-up request was already used. Open a new follow-up to change the message.']);
            }

            return $notification;
        }, attempts: 3);

        $dispatch->enqueue($notification->id, initial: true);

        return to_route('admin.draws.status', [$event, $draw], 303);
    }

    /** All result formats use the same parent and release check. Staff access is also enforced by route policy. */
    private function requireReleased(Event $event, GiveawayDraw $draw): void
    {
        abort_unless($draw->event_id === $event->id && $draw->resultsAvailable(), 404);
    }

    private function requireWinner(Event $event, GiveawayDraw $draw, GiveawayWinner $winner): void
    {
        $this->requireReleased($event, $draw);
        abort_if(app()->environment('stage') && ! StageRehearsal::allowsWinner($winner), 404);
        abort_unless($event->retired_at === null && $winner->draw_id === $draw->id && WinnerMail::enabled(), 404);
    }

    private function privateView(string $name, array $data): Response
    {
        return response()->view($name, $data)->header('Cache-Control', 'private, no-store');
    }
}
