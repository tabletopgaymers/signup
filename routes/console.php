<?php

use App\Actions\RegistrationLifecycle;
use App\Jobs\SyncNewsletterContact;
use App\Models\NewsletterSync;
use App\Models\RegistrationResponse;
use App\Services\HeroClient;
use App\Services\MailchimpAudience;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('hero:dry-run', function (HeroClient $client): int {
    if (! app()->environment('local', 'testing') || ! $client->ready()) {
        $this->error('Local Hero preview unavailable.');

        return 1;
    }

    $result = $client->dryRun([
        'email_address' => 'ribbon-preview@example.test', 'first_name' => 'River', 'last_name' => 'Example',
        'event_id' => 0, 'event_name' => 'Ribbon registration', 'accepted_at' => now('UTC')->toISOString(),
    ]);
    if ($result->error !== null) {
        $this->error('Preview failed ('.$result->error->value.').');

        return 1;
    }

    $this->info('Preview only, '.$result->data()['planned_hero_status'].', '.$result->data()['planned_xp_status'].'.');

    return 0;
})->purpose('Preview Hero with a fixed synthetic ribbon registration');

Artisan::command('newsletter:recover {--retry= : ID of a held newsletter sync to retry}', function (): int {
    if (config('services.mailchimp.enabled') !== true) {
        return 0;
    }

    $now = now('UTC');
    $id = $this->option('retry');
    if ($id !== null) {
        $target = MailchimpAudience::targetKey();
        if ($target === null || ! ctype_digit($id) || ! NewsletterSync::localOrigin()->whereKey($id)->where('state', 'failed')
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

Artisan::command('responses:recover', function (RegistrationLifecycle $lifecycle): void {
    if (RegistrationResponse::heroTarget() === null) {
        return;
    }
    try {
        RegistrationResponse::where('origin', app()->environment())->where('transport', RegistrationResponse::mailTransport())
            ->where('hero_target', RegistrationResponse::heroTarget())->whereNull('settled_at')
            ->select('id')->lazyById()->each(fn ($row) => $lifecycle->recover($row->id));
    } catch (Throwable) {
        throw new RuntimeException('Registration response recovery failed.');
    }
})->purpose('Recover missing registration jobs and retire private delivery data');

Schedule::command('responses:recover')->everyMinute()->withoutOverlapping(5);

Schedule::command('newsletter:recover')->everyMinute()->withoutOverlapping(2);

Schedule::command('winners:recover')->everyMinute()->withoutOverlapping(2);
