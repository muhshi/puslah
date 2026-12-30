<?php

use App\Http\Controllers\API\AttendanceController;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\SipetraWebhookController;
use App\Models\Attendance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;



Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');

Route::group(
    [
        'middleware' => 'auth:sanctum'
    ],
    function () {
        Route::get('/get-attendance-today', [AttendanceController::class, 'getAttendanceToday']);
        Route::get('/get-schedule', [AttendanceController::class, 'getSchedule']);
        Route::post('/store-attendance', [AttendanceController::class, 'store']);
        Route::get('/get-attendance-by-month-year/{month}/{year}', [AttendanceController::class, 'getAttendanceByMonthAndYear']);
        Route::post('/banned', [AttendanceController::class, 'banned']);
    }
);

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::middleware('auth:api')->get('/me', function (Request $request) {
    return $request->user();
});

// Telegram Bot Webhook Endpoint
Route::post('/telegram/webhook', function (\SergiX44\Nutgram\Nutgram $bot) {
    $bot->run();
});

// SIPETRA SSOT Profile Sync Webhook
Route::post('/webhooks/sipetra/user-updated', [SipetraWebhookController::class, 'userUpdated']);

