<?php

namespace App\Http\Controllers;

use App\Actions\ChangeConventionManager;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ConventionManagerController extends Controller
{
    public function index(Request $request): Response
    {
        $officers = User::officers();
        if ($request->user('web')->isMicrosoftTestUser()) {
            $officers->whereNotNull('microsoft_test_email');
        }

        return response()->view('admin.convention-managers.index', [
            'officers' => $officers->orderBy('name')->orderBy('id')->paginate(25),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, User $officer, ChangeConventionManager $change): RedirectResponse
    {
        $data = $request->validate(['granted' => ['required', 'boolean']]);
        $granted = (bool) $data['granted'];
        $updated = $change->handle($request->user('web'), $officer, $granted);

        $message = $updated
            ? ($granted ? 'Convention Manager access granted.' : 'Convention Manager access revoked.')
            : 'The officer already has the requested access.';

        return redirect()->route('admin.convention-managers.index', status: 303)->with('status', $message);
    }
}
