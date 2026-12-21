<?php

use App\Http\Controllers\Api\PublishController;
use Illuminate\Support\Facades\Route;

// External editorial worker → publish bridge. Bearer-token protected
// (App\Http\Middleware\EnsurePublishToken). Base path: /api.
Route::middleware('publish.token')->group(function () {
    Route::get('/health', [PublishController::class, 'health']);
    Route::post('/publish', [PublishController::class, 'publish']);
});
