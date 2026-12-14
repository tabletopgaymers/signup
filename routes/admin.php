<?php

use App\Http\Controllers\ConventionManagerController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\GiveawayDrawController;
use App\Http\Controllers\HeroRecoveryController;
use App\Http\Controllers\MicrosoftSignInController;
use App\Http\Controllers\MicrosoftTestSignInController;
use App\Http\Controllers\RecordPruningController;
use App\Http\Controllers\RegistrationBrowseController;
use App\Http\Controllers\RetirementSettlementController;
use App\Http\Controllers\WinnerMessageTemplateController;
use App\Http\Controllers\WinnerNotificationController;
use App\Http\Middleware\MicrosoftTestSession;
use App\Http\Middleware\RequireMicrosoftTestMode;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::get('/sign-in', [MicrosoftSignInController::class, 'show'])->name('login');
Route::get('/login', [MicrosoftSignInController::class, 'show']);
Route::middleware(RequireMicrosoftTestMode::class)->group(function (): void {
    Route::get('/mstest', [MicrosoftTestSignInController::class, 'show'])->name('microsoft-test.show');
    Route::post('/mstest', [MicrosoftTestSignInController::class, 'store'])->block(15, 20)->name('microsoft-test.store');
});
Route::get('/auth/microsoft/redirect', [MicrosoftSignInController::class, 'redirect'])
    ->middleware('throttle:30,1')->block(20, 25)->name('microsoft.redirect');
Route::get('/auth/microsoft/callback', [MicrosoftSignInController::class, 'callback'])
    ->block(30, 35)->name('microsoft.callback');
Route::post('/sign-out', [MicrosoftSignInController::class, 'logout'])
    ->middleware('auth:web')->withoutMiddleware(MicrosoftTestSession::class)->block(15, 20)->name('logout');
Route::view('/signed-out', 'auth.signed-out')->name('signed-out');

Route::prefix('admin')->name('admin.')->middleware('auth:web')->group(function (): void {
    Route::get('/', [RegistrationBrowseController::class, 'home'])
        ->can('viewAny', Registration::class)->name('home');
    Route::get('/registrations', [RegistrationBrowseController::class, 'index'])
        ->can('viewAny', Registration::class)->name('registrations.index');
    Route::prefix('hero-recovery')->name('hero-recovery.')->can('recoverHero', Registration::class)->group(function (): void {
        Route::get('/', [HeroRecoveryController::class, 'index'])->name('index');
        Route::post('/messages/{id}/cancel', [HeroRecoveryController::class, 'cancelUnsent'])->whereNumber('id')->block(15, 20)->name('cancel-unsent');
        Route::post('/follow-ups/{id}/cancel', [HeroRecoveryController::class, 'cancelUnsent'])->whereNumber('id')->block(15, 20);
        Route::post('/messages/{id}', [HeroRecoveryController::class, 'resolve'])->whereNumber('id')->block(15, 20)->name('resolve');
        Route::post('/{id}', [HeroRecoveryController::class, 'retry'])->whereNumber('id')->block(15, 20)->name('retry');
    });
    Route::get('/registrations.csv', [RegistrationBrowseController::class, 'export'])
        ->can('export', Registration::class)->name('registrations.export');
    Route::resource('events', EventController::class)->only(['index', 'create', 'store', 'edit', 'update'])
        ->middleware('can:manage,'.Event::class);
    Route::middleware('can:draw,'.Event::class)->name('draws.')->group(function (): void {
        Route::get('/draws', [GiveawayDrawController::class, 'events'])->name('events');
        Route::get('/events/{event}/draws', [GiveawayDrawController::class, 'index'])->name('index');
        Route::post('/events/{event}/draws/confirm', [GiveawayDrawController::class, 'confirm'])->name('confirm');
        Route::post('/events/{event}/draws', [GiveawayDrawController::class, 'store'])->name('store');
        Route::get('/events/{event}/draws/{draw}', [WinnerNotificationController::class, 'show'])->name('status');
        Route::get('/events/{event}/draws/{draw}/pickup', [WinnerNotificationController::class, 'print'])->name('print');
        Route::get('/events/{event}/draws/{draw}/pickup.csv', [WinnerNotificationController::class, 'export'])->name('export');
        Route::get('/events/{event}/draws/{draw}/winners/{winner}/follow-up', [WinnerNotificationController::class, 'editFollowUp'])->name('follow-up.edit');
        Route::post('/events/{event}/draws/{draw}/winners/{winner}/follow-up', [WinnerNotificationController::class, 'storeFollowUp'])->name('follow-up.store');
    });
    Route::get('/winner-message', [WinnerMessageTemplateController::class, 'edit'])
        ->can('manage', Event::class)->name('winner-message.edit');
    Route::put('/winner-message', [WinnerMessageTemplateController::class, 'update'])
        ->can('manage', Event::class)->name('winner-message.update');
    Route::prefix('retention')->name('retention.')->can('prune', Registration::class)->group(function (): void {
        Route::get('/', [RecordPruningController::class, 'select'])->name('select');
        Route::get('/preview', [RecordPruningController::class, 'select']);
        Route::post('/preview', [RecordPruningController::class, 'preview'])->name('preview');
        Route::post('/download', [RecordPruningController::class, 'download'])->block(15, 20)->name('download');
        Route::post('/confirm', [RecordPruningController::class, 'destroy'])->block(15, 20)->name('destroy');
    });
    Route::prefix('events/{event}/retirement')->name('retirement.')->can('retire', 'event')->group(function (): void {
        Route::get('/', [RecordPruningController::class, 'select'])->name('select');
        Route::get('/preview', [RecordPruningController::class, 'select']);
        Route::post('/preview', [RecordPruningController::class, 'preview'])->name('preview');
        Route::post('/download', [RecordPruningController::class, 'download'])->block(15, 20)->name('download');
        Route::post('/confirm', [RecordPruningController::class, 'destroy'])->block(15, 20)->name('destroy');
    });
    Route::prefix('events/{event}/retirement/notifications/{notification}')->name('retirement.settlement.')
        ->can('settleRetirement', ['event', 'notification'])->group(function (): void {
            Route::get('/settle', [RetirementSettlementController::class, 'review'])->name('review');
            Route::post('/settle', [RetirementSettlementController::class, 'store'])->block(15, 20)->name('store');
        });
    Route::get('/convention-managers', [ConventionManagerController::class, 'index'])
        ->can('manageConventionManagers', User::class)->name('convention-managers.index');
    Route::patch('/convention-managers/{officer}', [ConventionManagerController::class, 'update'])
        ->can('changeConventionManager', 'officer')->name('convention-managers.update');
});
