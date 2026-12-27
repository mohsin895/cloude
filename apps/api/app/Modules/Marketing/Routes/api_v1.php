<?php

declare(strict_types=1);

use App\Modules\Marketing\Http\Controllers\PublicContactController;
use App\Modules\Marketing\Http\Controllers\PublicTrackingController;
use Illuminate\Support\Facades\Route;

Route::prefix('public')->as('public.')->group(function () {
    Route::get('tracking', PublicTrackingController::class)->name('tracking');
    Route::post('contact', PublicContactController::class)->middleware(['site.key', 'throttle:public-forms'])->name('contact');
});
