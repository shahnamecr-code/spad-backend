<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

require __DIR__ . "/customer/route.php";

Route::prefix('spad-tools/access')->middleware([
    'auth:sanctum', \App\Http\Middleware\EnsureEngineeringMembership::class . ':customer', 'throttle:30,1,spad-engineering-access',
])->group(function () {
    Route::get('/', [\App\Http\Controllers\SpadEngineeringAccessController::class, 'show']);
    Route::post('/', [\App\Http\Controllers\SpadEngineeringAccessController::class, 'enroll']);
});

Route::get('spad-tools/rates/{code}', [\App\Http\Controllers\SpadToolsRatesController::class, 'active'])
    ->where('code', '[a-z][a-z0-9-]{0,63}')->middleware('throttle:30,1');

Route::prefix('spad-tools/library')->middleware(['auth:sanctum', \App\Http\Middleware\EnsureEngineeringMembership::class, 'throttle:30,1'])->group(function () {
    $controller = \App\Http\Controllers\SpadToolsLibraryController::class;
    Route::get('/', [$controller, 'index']);
    Route::put('preferences', [$controller, 'savePreferences']);
    Route::put('results/{tool}', [$controller, 'saveResult'])->whereNumber('tool');
    Route::delete('results/{tool}', [$controller, 'deleteResult'])->whereNumber('tool');
});

Route::prefix('spad-tools/ai')->middleware(['auth:sanctum', \App\Http\Middleware\EnsureEngineeringMembership::class])->group(function () {
    Route::get('status', [\App\Http\Controllers\SpadToolsAiController::class, 'status'])->middleware('throttle:20,1');
    Route::post('{tool}', [\App\Http\Controllers\SpadToolsAiController::class, 'run'])
        ->whereNumber('tool')->middleware('throttle:3,1');
});

Route::post('construction-tools/zoning', [\App\Http\Controllers\ShirazZoningController::class, 'lookup'])
    ->middleware('throttle:12,1');
Route::get('account/service-results', \App\Http\Controllers\AccountServiceResultsController::class)
    ->middleware(['auth:sanctum', 'throttle:30,1']);

Route::group(['prefix' => 'admin'], function () {
    Route::post('login', [\App\Http\Controllers\Admin\Auth\LoginController::class, 'login']);
    Route::post('registerShop', [\App\Http\Controllers\Admin\Auth\RegisterShopController::class, 'register']);
    Route::post('verifyEmail', [\App\Http\Controllers\Admin\Auth\RegisterShopController::class, 'verify_email']);
    Route::put('verifyEmail', [\App\Http\Controllers\Admin\Auth\RegisterShopController::class, 'send_again_verify_email']);
    Route::post('verifyMobile', [\App\Http\Controllers\Admin\Auth\RegisterShopController::class, 'verify_mobile']);
    Route::put('verifyMobile', [\App\Http\Controllers\Admin\Auth\RegisterShopController::class, 'send_again_verify_mobile']);
    Route::post('completeRegister', [\App\Http\Controllers\Admin\Auth\RegisterShopController::class, 'completeRegister']);
    Route::post('contactInfo', [\App\Http\Controllers\Admin\Auth\RegisterShopController::class, 'contactInfo']);
    Route::post('businessInfo', [\App\Http\Controllers\Admin\Auth\RegisterShopController::class, 'businessInfo']);
    Route::post('uploadDocument', [\App\Http\Controllers\Admin\Auth\RegisterShopController::class, 'uploadDocument']);

    Route::group(['middleware' => ['auth:sanctum,admin']], function () {
        Route::get('user', function () {
            $user = auth('admin')->user();
            if ($user->shop_id != null) {
                if ($result = $user->shop->getStepByStatus()) {
                    return $result;
                }
            }
            return new \App\Http\Resources\AdminResource($user);
        });
        Route::post('logout', [\App\Http\Controllers\Admin\Auth\LoginController::class, 'logout']);
        require __DIR__ . "/admin-route.php";
        require __DIR__ . "/admin/route.php";
        require __DIR__ . "/admin/whatsapp-market.php";

//        Route::post('file', [\App\Http\Controllers\Admin\FilesController::class, 'get']);
//        Route::post('file/create', [\App\Http\Controllers\Admin\FilesController::class, 'create']);
//        Route::post('file/upload', [\App\Http\Controllers\Admin\FilesController::class, 'upload']);

    });

});

Route::get('has_license',function (){
    return response()->json([
        'license'=>checkHasLicense()
    ]);
});


Route::prefix('spad-tools/media')->middleware(['auth:sanctum', \App\Http\Middleware\EnsureEngineeringMembership::class])->group(function () {
    Route::get('status/{provider}', [\App\Http\Controllers\SpadToolsMediaController::class, 'status'])
        ->where('provider', 'runway')->middleware('throttle:20,1,spad-media-config');
    Route::post('video', [\App\Http\Controllers\SpadToolsMediaController::class, 'startVideo'])
        ->middleware('throttle:2,1440,spad-media-video-create');
    Route::get('video/{job}', [\App\Http\Controllers\SpadToolsMediaController::class, 'videoStatus'])
        ->whereUuid('job')->middleware('throttle:12,1,spad-media-video-status');
});

Route::post('spad-tools/native/{tool}', [\App\Http\Controllers\SpadToolsNativeController::class, 'run'])
    ->whereNumber('tool')->middleware(['auth:sanctum', \App\Http\Middleware\EnsureEngineeringMembership::class, 'throttle:12,10,spad-native-tools']);
