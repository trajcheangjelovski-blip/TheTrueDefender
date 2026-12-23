<?php

use App\Http\Controllers\Api\PublishController;
use Illuminate\Support\Facades\Route;

// External editorial worker → publish bridge. Bearer-token protected
// (App\Http\Middleware\EnsurePublishToken). Base path: /api.
Route::middleware('publish.token')->group(function () {
    Route::get('/health', [PublishController::class, 'health']);

    // Read endpoints the worker uses to plan a run.
    Route::get('/plan', [PublishController::class, 'plan']);         // slots / cap / pacing
    Route::get('/recent', [PublishController::class, 'recent']);     // dedup against covered events
    Route::get('/sources', [PublishController::class, 'sources']);   // configured news feeds

    // Write.
    Route::post('/publish', [PublishController::class, 'publish']);  // news + opinion columns

    // Daily quiz.
    Route::get('/quiz/stories', [PublishController::class, 'quizStories']);
    Route::post('/quiz', [PublishController::class, 'quizStore']);
});
