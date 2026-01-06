<?php

use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\ReservationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| API v1 routes for Event Reservation System
|
| @see Requirements 7.2, 8.2, 8.3
|
*/

Route::prefix('v1')->group(function () {
    // Health check (public)
    Route::get('/health', HealthController::class);

    // Events - Public endpoints
    Route::get('/events', [EventController::class, 'index'])
        ->middleware('throttle.read');

    Route::get('/events/{id}', [EventController::class, 'show'])
        ->where('id', '[0-9]+')
        ->middleware('throttle.read');

    // Events - Auth required
    Route::post('/events', [EventController::class, 'store'])
        ->middleware(['auth:sanctum']);

    // Reservations - Auth required
    // Middleware order: auth:sanctum → idempotency → throttle.reserve
    // Rationale: Idempotency before Throttle ensures cached replays don't consume rate limit quota
    Route::post('/events/{eventId}/reservations', [ReservationController::class, 'store'])
        ->where('eventId', '[0-9]+')
        ->middleware(['auth:sanctum', 'idempotency', 'throttle.reserve']);

    Route::get('/me/reservations', [ReservationController::class, 'index'])
        ->middleware(['auth:sanctum', 'throttle.read']);

    Route::post('/reservations/{id}/cancel', [ReservationController::class, 'cancel'])
        ->where('id', '[0-9]+')
        ->middleware(['auth:sanctum', 'throttle.cancel']);
});
