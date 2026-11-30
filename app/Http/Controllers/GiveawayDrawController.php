<?php

namespace App\Http\Controllers;

use App\Actions\DispatchWinnerNotifications;
use App\Actions\RunGiveawayDraw;
use App\Models\Event;
use App\Models\WinnerMessageTemplate;
use App\Services\WinnerMail;
use App\Services\WinnerMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class GiveawayDrawController extends Controller
{
    public function events(): View
    {
        return view('admin.draws.events', ['events' => Event::orderByDesc('starts_at')->orderByDesc('id')->paginate(25)]);
    }

    public function index(Event $event): View
    {
        return view('admin.draws.index', [
            'event' => $event,
            'kinds' => $event->availableDrawKinds(),
            'draws' => $event->giveawayDraws()->orderByDesc('id')->paginate(25),
            'result' => $event->giveawayDraws()->find(session('draw_result_id')),
        ]);
    }

    public function confirm(Request $request, Event $event, WinnerMessage $messages): View|Response
    {
        $inputs = $request->validate([
            'kind' => ['required', Rule::in($event->availableDrawKinds())],
            'count' => ['required', 'integer', 'min:1', 'max:4294967295'],
        ]);
        $kind = $inputs['kind'];
        $count = (int) $inputs['count'];
        $requestId = (string) Str::uuid();

        $enabled = WinnerMail::enabled();
        $stock = $enabled ? WinnerMessageTemplate::stock() : null;
        $message = null;
        if ($enabled && $request->has('preview')) {
            try {
                $message = $messages->fromRequest($request);
            } catch (ValidationException $exception) {
                $errors = (new ViewErrorBag)->put('default', $exception->validator->errors());
                $draft = $request->only('subject', 'html');

                return response()->view('admin.draws.confirm', compact('event', 'kind', 'count', 'stock', 'errors', 'draft') + [
                    'message' => null, 'preview' => null, 'confirmation' => null,
                ], 422);
            }
        }
        $preview = $message === null ? null : $messages->personalize($message['subject'], $message['html'], 'Sample', 'Winner', $event->name);
        $confirmation = ! $enabled || $message !== null ? $this->confirmation($request, $event, $requestId, $kind, $count, $message) : null;

        return view('admin.draws.confirm', compact('event', 'kind', 'count', 'requestId', 'stock', 'preview', 'message', 'confirmation'));
    }

    public function store(Request $request, Event $event, RunGiveawayDraw $run, DispatchWinnerNotifications $dispatch, WinnerMessage $messages): RedirectResponse
    {
        try {
            if (is_string($body = $request->input('html'))) {
                $request->merge(['html' => $messages->canonicalHtml($body)]);
            }
            $inputs = $request->validate([
                'request_id' => ['required', 'uuid'],
                'kind' => ['required', Rule::in(['regular', 'final', 'supplemental'])],
                'count' => ['required', 'integer', 'min:1', 'max:4294967295'],
                'subject' => ['nullable', 'required_with:html', 'string', 'max:200'],
                'html' => ['nullable', 'required_with:subject', 'string', 'max:'.WinnerMessage::MAX_HTML_LENGTH],
                'confirmation' => ['required', 'string', 'size:64'],
            ]);
            $count = (int) $inputs['count'];
            // Only the sanitized, signed preview can become the draw snapshot.
            $message = isset($inputs['subject'], $inputs['html']) ? ['subject' => $inputs['subject'], 'html' => $inputs['html']] : null;
            $confirmation = $this->confirmation($request, $event, $inputs['request_id'], $inputs['kind'], $count, $message);
            if (! hash_equals($confirmation, $inputs['confirmation'])) {
                throw ValidationException::withMessages(['kind' => 'These inputs changed. Review them to start a new draw request.']);
            }

            $draw = $run->handle($event, $request->user(), $inputs['request_id'], $inputs['kind'], $count, $message);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('admin.draws.index', $event));
        }

        if ($draw->dispatch_deadline_at !== null) {
            $dispatch->initial($draw);

            return to_route('admin.draws.status', [$event, $draw], 303);
        }

        return to_route('admin.draws.index', $event, 303)->with('draw_result_id', $draw->id);
    }

    /** A confirmation covers the exact inputs shown to the officer and stays valid for a lost-response retry. */
    private function confirmation(Request $request, Event $event, string $requestId, string $kind, int $count, ?array $message): string
    {
        $fingerprint = RunGiveawayDraw::fingerprint($event, $request->user(), $kind, $count, $message);

        return hash_hmac('sha256', $requestId.':'.$fingerprint, config('app.key'));
    }
}
