<?php

namespace App\Console\Commands;

use App\Actions\DispatchWinnerNotifications;
use App\Jobs\SendWinnerNotification;
use App\Models\GiveawayDraw;
use App\Models\WinnerNotification;
use Illuminate\Console\Command;

class RecoverWinnerNotifications extends Command
{
    protected $signature = 'winners:recover';

    protected $description = 'Release interrupted draw results and recover unsettled winner notification jobs';

    public function handle(DispatchWinnerNotifications $dispatch): int
    {
        // The reserved Stage rehearsal uses immediate dispatch and its own inspected queue.
        if (app()->environment('stage')) {
            return self::SUCCESS;
        }

        $now = now('UTC');
        GiveawayDraw::whereNull('results_released_at')->where('dispatch_deadline_at', '<=', $now)
            ->lazyById()->each(fn (GiveawayDraw $draw) => $dispatch->releaseResults($draw->id));

        WinnerNotification::where('send_state', 'sending')->where('claim_expires_at', '<=', $now)
            ->lazyById()->each(fn (WinnerNotification $notification) => SendWinnerNotification::expireClaim($notification->id));

        WinnerNotification::where('send_state', 'pending')->whereNull('queued_attempt')
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
            ->whereHas('winner.draw', fn ($draw) => $draw->whereNotNull('results_released_at'))
            ->orderBy('id')->limit(100)->pluck('id')
            ->each(fn (int $id) => $dispatch->enqueue($id));

        return self::SUCCESS;
    }
}
