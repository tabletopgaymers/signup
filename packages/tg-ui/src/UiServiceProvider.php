<?php

namespace TabletopGaymers\Ui;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use TabletopGaymers\Ui\Http\Middleware\EnsureGuideIsAvailable;
use TabletopGaymers\Ui\View\ItemsTable;

class UiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tg-ui.php', 'tg-ui');
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'tg-ui');
        Blade::component(ItemsTable::class, 'tg-ui::app.items-table');

        $this->publishes([
            __DIR__.'/../config/tg-ui.php' => config_path('tg-ui.php'),
        ], 'tg-ui-config');
        $this->publishes([
            __DIR__.'/../public' => public_path('vendor/tg-ui'),
        ], 'tg-ui-assets');

        if (EnsureGuideIsAvailable::allows($this->app)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/guide.php');
        }
    }
}
