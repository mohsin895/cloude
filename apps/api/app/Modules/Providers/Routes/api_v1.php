<?php

declare(strict_types=1);

use App\Modules\Providers\Http\Controllers\PublicLocationController;
use Illuminate\Support\Facades\Route;

Route::prefix('public')->as('public.')->group(function () {
    Route::get('locations', PublicLocationController::class)->name('locations');
});
