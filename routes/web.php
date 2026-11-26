<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome');

if (app()->environment('local')) {
    Route::get('/_setup/database', function () {
        abort_unless(app()->environment('local'), 404);

        // Query a migrated table so Herd Insights can capture a real SQL read.
        DB::table('migrations')->exists();

        return response()->json(['database' => 'ok'])
            ->header('Cache-Control', 'no-store');
    });
}
