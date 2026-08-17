<?php

use App\Http\Middleware\DisableCors;
use App\Http\Middleware\TokenAuthMiddleware;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

//Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
//    return $request->user();
//});

Route::get('metrics', \App\Http\Controllers\MetricsController::class)
    ->middleware('metrics.restrict');

Route::middleware(DisableCors::class)->group(function () {
    Route::middleware([
        DisableCors::class,
    ])->get('proxy/image', [\App\Http\Controllers\ProxyController::class, 'image']);
    Route::get('resource-pack/{publicId}', [\App\Http\Controllers\ResourcePackController::class, 'show'])
        ->where('publicId', '[A-Za-z0-9\-]+');

    Route::post('user/register', [\App\Http\Controllers\UserController::class, 'create']);

    Route::middleware([
        DisableCors::class,
        TokenAuthMiddleware::class,
    ])->group(function () {
        Route::get('user/auth', [\App\Http\Controllers\UserController::class, 'auth']);
        Route::patch('user/nickname', [\App\Http\Controllers\UserController::class, 'changeNickname']);
        Route::get('user/rooms', [\App\Http\Controllers\UserController::class, 'rooms']);
        Route::get('worker/available', [\App\Http\Controllers\WorkerController::class, 'available']);
        Route::post('worker/heartbeat', [\App\Http\Controllers\WorkerController::class, 'heartbeat']);
        Route::post('worker/release', [\App\Http\Controllers\WorkerController::class, 'release']);
        Route::prefix('resource-pack')->group(function () {
            Route::get('', [\App\Http\Controllers\ResourcePackController::class, 'index']);
            Route::post('', [\App\Http\Controllers\ResourcePackController::class, 'store']);
            Route::patch('{resourcePack}', [\App\Http\Controllers\ResourcePackController::class, 'update']);
            Route::delete('{resourcePack}', [\App\Http\Controllers\ResourcePackController::class, 'destroy']);
        });

        Route::prefix('room')->group(function() {
            Route::put('', [\App\Http\Controllers\RoomController::class, 'create']);
            Route::put('bot', [\App\Http\Controllers\RoomController::class, 'createBot']);
            Route::get('bot', [\App\Http\Controllers\RoomController::class, 'listBotRooms']);
            Route::prefix('{roomUuid}')
                ->whereUuid('roomUuid')
                ->group(function() {
                Route::get('', [\App\Http\Controllers\RoomController::class, 'get']);
                Route::get('snapshotsChart', [\App\Http\Controllers\RoomController::class, 'snapshotsChart']);
                Route::prefix('snapshots')->group(function() {
                    Route::get('', [\App\Http\Controllers\RoomController::class, 'snapshots']);
                    Route::get('{ingameTime}', [\App\Http\Controllers\RoomController::class, 'snapshot']);
                });
            });
        });
    });
});
