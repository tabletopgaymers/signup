<?php

namespace App\Http\Controllers;

use App\Jobs\ResolveHeroRegistration;
use App\Models\RegistrationResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class HeroRecoveryController extends Controller
{
    public function index(): Response
    {
        $holds = RegistrationResponse::where('origin', app()->environment())
            ->where('hero_target', RegistrationResponse::LOCAL_HERO)->where('transport', 'smtp')
            ->where('hero_state', 'held')->orderBy('id')->paginate(20);

        return response()->view('admin.hero-recovery', compact('holds'))->header('Cache-Control', 'private, no-store');
    }

    public function retry(Request $request, int $id): RedirectResponse
    {
        $request->validate(['reconciled' => 'required|accepted']);
        $queued = (new ResolveHeroRegistration($id))->retry($request->user()->id);

        return redirect()->route('admin.hero-recovery.index')->with('status', $queued
            ? 'One Hero retry queued. No confirmation will be resent.'
            : 'Retry unavailable. Check the hold, earlier requests and current settings.');
    }
}
