<?php

use App\Http\Controllers\RegistrationController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', [RegistrationController::class, 'create'])->name('registrations.create')->block(15, 20);
Route::post('/registrations', [RegistrationController::class, 'store'])->name('registrations.store')->block(15, 20);
Route::get('/registrations/thank-you', [RegistrationController::class, 'thankYou'])->name('registrations.thank-you')->block(15, 20);
Route::get('/registrations/thank-you/newsletter', [RegistrationController::class, 'newsletterReceipt'])
    ->name('registrations.newsletter-receipt')->block(15, 20);

require __DIR__.'/admin.php';

if (app()->environment('local')) {
    Route::get('/_setup/database', function () {
        abort_unless(app()->environment('local'), 404);

        // Query a migrated table so Herd Insights can capture a real SQL read.
        DB::table('migrations')->exists();

        return response()->json(['database' => 'ok'])
            ->header('Cache-Control', 'no-store');
    });
}
