<?php

use Illuminate\Support\Facades\Route;
use TabletopGaymers\Ui\Http\Middleware\EnsureGuideIsAvailable;

Route::middleware([EnsureGuideIsAvailable::class, ...config('tg-ui.guide.middleware')])
    ->prefix(config('tg-ui.guide.prefix'))
    ->name('tg-ui.guide.')
    ->group(function (): void {
        Route::view('/', 'tg-ui::guide.index')->name('index');

        foreach (['presentation', 'forms', 'notifications', 'workflow', 'tabbed-form', 'table-sections', 'print'] as $page) {
            Route::view($page, 'tg-ui::guide.'.$page)->name($page);
        }
    });
