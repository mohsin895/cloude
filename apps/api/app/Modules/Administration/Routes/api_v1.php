<?php

declare(strict_types=1);

use App\Modules\Administration\Http\Controllers\PublicSiteController;
use Illuminate\Support\Facades\Route;

Route::prefix('public')->as('public.')->group(function () {
    Route::get('site', PublicSiteController::class)->name('site');
});
