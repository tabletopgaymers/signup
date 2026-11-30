<?php

namespace App\Http\Controllers;

use App\Models\WinnerMessageTemplate;
use App\Services\WinnerMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WinnerMessageTemplateController extends Controller
{
    public function edit(): View
    {
        return view('admin.winner-notifications.template', ['template' => WinnerMessageTemplate::stock()]);
    }

    public function update(Request $request, WinnerMessage $messages): RedirectResponse
    {
        WinnerMessageTemplate::updateOrCreate(['id' => 1], $messages->fromRequest($request) + ['editor_id' => $request->user()->id]);

        return to_route('admin.winner-message.edit', status: 303)->with('status', 'Stock message saved.');
    }
}
