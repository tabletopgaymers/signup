<?php

namespace App\Http\Controllers;

use App\Actions\RunGiveawayDraw;
use App\Models\Event;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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

    public function confirm(Request $request, Event $event): View
    {
        $inputs = $request->validate([
            'kind' => ['required', Rule::in($event->availableDrawKinds())],
            'count' => ['required', 'integer', 'min:1', 'max:4294967295'],
        ]);
        $kind = $inputs['kind'];
        $count = (int) $inputs['count'];
        $requestId = (string) Str::uuid();

        return view('admin.draws.confirm', compact('event', 'kind', 'count', 'requestId') + [
            'confirmation' => $this->confirmation($request, $event, $requestId, $kind, $count),
        ]);
    }

    public function store(Request $request, Event $event, RunGiveawayDraw $run): RedirectResponse
    {
        try {
            $inputs = $request->validate([
                'request_id' => ['required', 'uuid'],
                'kind' => ['required', Rule::in(['regular', 'final', 'supplemental'])],
                'count' => ['required', 'integer', 'min:1', 'max:4294967295'],
                'confirmation' => ['required', 'string', 'size:64'],
            ]);
            $count = (int) $inputs['count'];
            $confirmation = $this->confirmation($request, $event, $inputs['request_id'], $inputs['kind'], $count);
            if (! hash_equals($confirmation, $inputs['confirmation'])) {
                throw ValidationException::withMessages(['kind' => 'These inputs changed. Review them to start a new draw request.']);
            }

            $draw = $run->handle($event, $request->user(), $inputs['request_id'], $inputs['kind'], $count);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('admin.draws.index', $event));
        }

        return to_route('admin.draws.index', $event, 303)->with('draw_result_id', $draw->id);
    }

    /** A confirmation covers the exact inputs shown to the officer and stays valid for a lost-response retry. */
    private function confirmation(Request $request, Event $event, string $requestId, string $kind, int $count): string
    {
        $fingerprint = RunGiveawayDraw::fingerprint($event, $request->user(), $kind, $count);

        return hash_hmac('sha256', $requestId.':'.$fingerprint, config('app.key'));
    }
}
