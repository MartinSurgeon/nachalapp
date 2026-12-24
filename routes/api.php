<?php

use App\Http\Controllers\Api\AreaController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\GatheringController;
use App\Http\Controllers\Api\MemberController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\MinistryController;
use App\Http\Controllers\Api\NoteController;
use App\Http\Controllers\Api\PasswordController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\TitleController;
use App\Http\Controllers\Api\WorkerController;
use App\Http\Middleware\EnsurePasswordIsSet;
use Illuminate\Support\Facades\Route;

/*
| JSON endpoints for the app. Loaded from web.php under /api, so they use the
| normal session cookie and CSRF protection (the app runs on the same domain).
*/

// Hands out a fresh XSRF-TOKEN cookie when the old one has expired.
Route::get('csrf', fn () => response()->noContent());

Route::post('login', [AuthController::class, 'login'])->middleware('throttle:20,1');
Route::post('logout', [AuthController::class, 'logout']);

Route::middleware('auth')->group(function () {
    Route::get('me', [AuthController::class, 'me']);
    Route::put('password', [PasswordController::class, 'update']);

    // Everything else needs a password chosen first (not just a one-time code).
    Route::middleware(EnsurePasswordIsSet::class)->group(function () {
        // Throttled because changing the number checks the password.
        Route::put('profile', [ProfileController::class, 'update'])->middleware('throttle:20,1');

        Route::get('sync', SyncController::class);

        Route::post('members/{id}', [MemberController::class, 'upsert'])->whereUuid('id');
        Route::delete('members/{id}', [MemberController::class, 'destroy'])->whereUuid('id');
        Route::get('members/{id}/photo', [MemberController::class, 'photo'])->whereUuid('id');
        Route::post('members/{id}/archive', [MemberController::class, 'archive'])->whereUuid('id');
        Route::delete('members/{id}/archive', [MemberController::class, 'restore'])->whereUuid('id');

        Route::post('notes/{id}', [NoteController::class, 'upsert'])->whereUuid('id');
        Route::delete('notes/{id}', [NoteController::class, 'destroy'])->whereUuid('id');

        Route::post('ministries', [MinistryController::class, 'store']);
        Route::put('ministries/{ministry}', [MinistryController::class, 'update']);
        Route::delete('ministries/{ministry}', [MinistryController::class, 'destroy']);

        Route::post('titles', [TitleController::class, 'store']);
        Route::put('titles/{title}', [TitleController::class, 'update']);
        Route::delete('titles/{title}', [TitleController::class, 'destroy']);

        Route::post('areas', [AreaController::class, 'store']);
        Route::put('areas/{area}', [AreaController::class, 'update']);
        Route::post('areas/{id}/merge', [AreaController::class, 'merge'])->whereNumber('id');
        Route::delete('areas/{id}', [AreaController::class, 'destroy'])->whereNumber('id');

        Route::post('gatherings/{id}', [GatheringController::class, 'upsert'])->whereUuid('id');
        Route::delete('gatherings/{id}', [GatheringController::class, 'destroy'])->whereUuid('id');

        Route::post('services', [ServiceController::class, 'store']);
        Route::put('services/{service}', [ServiceController::class, 'update']);
        Route::post('services/{service}/people', [ServiceController::class, 'people']);
        Route::delete('services/{service}', [ServiceController::class, 'destroy']);

        Route::get('messages', [MessageController::class, 'index']);
        Route::get('messages/balance', [MessageController::class, 'balance']);
        Route::put('messages/birthday', [MessageController::class, 'updateBirthday']);
        Route::get('messages/{id}', [MessageController::class, 'show'])->whereUuid('id');
        Route::post('messages/{id}', [MessageController::class, 'send'])->whereUuid('id')->middleware('throttle:20,1');

        Route::put('settings/birth-year', [SettingController::class, 'birthYear']);

        Route::get('workers', [WorkerController::class, 'index']);
        Route::post('workers', [WorkerController::class, 'store']);
        Route::put('workers/{worker}', [WorkerController::class, 'update']);
        Route::post('workers/{worker}/code', [WorkerController::class, 'resetCode']);
        Route::delete('workers/{worker}', [WorkerController::class, 'destroy']);
    });
});

Route::any('{any}', fn () => response()->json(['message' => 'Not found.'], 404))->where('any', '.*');
