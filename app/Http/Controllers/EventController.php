<?php

namespace App\Http\Controllers;

use App\Actions\SaveEvent;
use App\Http\Requests\SaveEventRequest;
use App\Models\Event;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

class EventController extends Controller
{
    public function index(): Response
    {
        return response()->view('admin.events.index', [
            'events' => Event::orderByDesc('start_date')->orderBy('name')->orderBy('id')->paginate(25),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function create(): Response
    {
        return $this->form(new Event);
    }

    public function store(SaveEventRequest $request, SaveEvent $save): RedirectResponse
    {
        $event = $save->handle(null, $request->validated());

        return redirect()->route('admin.events.edit', $event, status: 303)->with('status', 'Event created.');
    }

    public function edit(Event $event): Response
    {
        return $this->form($event);
    }

    public function update(SaveEventRequest $request, Event $event, SaveEvent $save): RedirectResponse
    {
        $save->handle($event, $request->validated());

        return redirect()->route('admin.events.edit', $event, status: 303)->with('status', 'Event saved.');
    }

    private function form(Event $event): Response
    {
        return response()->view('admin.events.form', [
            'event' => $event,
            'timezones' => DateTimeZone::listIdentifiers(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
