<?php

use App\Jobs\SyncNewsletterContact;
use App\Models\NewsletterSync;
use App\Services\MailchimpAudience;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('newsletter:recover {--retry= : ID of a held newsletter sync to retry}', function (): int {
    if (config('services.mailchimp.enabled') !== true) {
        return 0;
    }

    $now = now('UTC');
    $id = $this->option('retry');
    if ($id !== null) {
        $target = MailchimpAudience::targetKey();
        if ($target === null || ! ctype_digit($id) || ! NewsletterSync::whereKey($id)->where('state', 'failed')
            ->where('target_key', $target)->where('attempts', '<=', NewsletterSync::MAX_ATTEMPTS)
            ->where(fn ($sync) => $sync->whereNull('outcome')->orWhere('outcome', '!=', NewsletterSync::RETRY_AFTER_OUT_OF_RANGE))
            ->update([
                'state' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => $now->format('Y-m-d H:i:s.u'),
                'dispatch_after' => null,
            ])) {
            $this->error('Specify a retryable held newsletter sync for the configured audience.');

            return 1;
        }
        SyncNewsletterContact::enqueueIfDue((int) $id);

        return 0;
    }

    $due = NewsletterSync::dispatchable($now)->orderBy('next_attempt_at')->orderBy('id')->limit(50)->pluck('id');
    $due->each(fn (int $syncId) => SyncNewsletterContact::enqueueIfDue($syncId));

    return 0;
})->purpose('Recover queued newsletter work and optionally retry a held item after review');

Schedule::command('newsletter:recover')->everyMinute()->withoutOverlapping(2);

Schedule::command('winners:recover')->everyMinute()->withoutOverlapping(2);
