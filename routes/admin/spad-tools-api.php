<?php

Route::prefix('spad-tools-api')->middleware('throttle:15,1,spad-tools-settings')->group(function () {
    Route::get('/', [\App\Http\Controllers\Admin\SpadToolsApiSettingsController::class, 'show']);
    Route::put('/', [\App\Http\Controllers\Admin\SpadToolsApiSettingsController::class, 'save']);
    Route::post('verify', [\App\Http\Controllers\Admin\SpadToolsApiSettingsController::class, 'verify'])->middleware('throttle:4,1,spad-tools-verify');
    Route::post('activate', [\App\Http\Controllers\Admin\SpadToolsApiSettingsController::class, 'activate'])->middleware('throttle:6,1,spad-tools-activate');
    Route::post('deactivate', [\App\Http\Controllers\Admin\SpadToolsApiSettingsController::class, 'deactivate']);
});


Route::prefix('spad-tools-api/providers/{provider}')->where(['provider' => 'runway|removebg|cloudconvert'])
    ->middleware('throttle:15,1,spad-tools-providers')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\SpadToolsApiSettingsController::class, 'show']);
        Route::put('/', [\App\Http\Controllers\Admin\SpadToolsApiSettingsController::class, 'save']);
        Route::post('verify', [\App\Http\Controllers\Admin\SpadToolsApiSettingsController::class, 'verify'])->middleware('throttle:4,1,spad-tools-provider-verify');
        Route::post('activate', [\App\Http\Controllers\Admin\SpadToolsApiSettingsController::class, 'activate'])->middleware('throttle:6,1,spad-tools-provider-activate');
        Route::post('deactivate', [\App\Http\Controllers\Admin\SpadToolsApiSettingsController::class, 'deactivate']);
    });

Route::prefix('spad-tools-rates')->middleware('throttle:30,1')->group(function () {
    Route::get('/', [\App\Http\Controllers\SpadToolsRatesController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\SpadToolsRatesController::class, 'store']);
});
