<?php

namespace App\Providers;

use App\Services\StaffMicrosoftProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // A copied Stage database must remain provider-inert even with stale cached settings.
        if ($this->app->environment('stage')) {
            $this->app['config']->set('services.mailchimp.enabled', false);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(SocialiteWasCalled::class, function (SocialiteWasCalled $event): void {
            $event->extendSocialite('microsoft', StaffMicrosoftProvider::class);
        });
    }
}
