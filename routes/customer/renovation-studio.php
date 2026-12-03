<?php

use App\Http\Controllers\RenovationStudioController as S;
use Illuminate\Support\Facades\Route;

// Tours, the catalog, room layouts and approximate quotes are public. Saved designs require login.
Route::prefix('online-renovation/studio')->group(function () {
    Route::get('tours', [S::class, 'tours']);
    Route::get('tours/{tourId}', [S::class, 'tour'])->whereNumber('tourId');
    Route::get('products', [S::class, 'products']);
    Route::get('layout/{tourId}/{sceneKey}', [S::class, 'layout'])->whereNumber('tourId')->where('sceneKey', '[a-z0-9:_-]{1,60}');
    Route::post('layout/{tourId}/{sceneKey}/analyze', [S::class, 'analyze'])->whereNumber('tourId')
        ->where('sceneKey', '[a-z0-9:_-]{1,60}')->middleware('throttle:8,10,spad-studio-analysis');
    Route::post('quote', [S::class, 'quote'])->middleware('throttle:40,1,spad-studio-quote');
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('designs', [S::class, 'mine']);
        Route::get('designs/{id}', [S::class, 'show'])->whereNumber('id');
        // Creating and updating share a limit, separate from confirming execution.
        Route::post('designs', [S::class, 'save'])->middleware('throttle:30,1,spad-studio-save');
        Route::put('designs/{id}', [S::class, 'save'])->whereNumber('id')->middleware('throttle:30,1,spad-studio-save');
        Route::post('designs/{id}/submit', [S::class, 'submit'])->whereNumber('id')->middleware('throttle:4,1,spad-studio-submit');
    });
});
