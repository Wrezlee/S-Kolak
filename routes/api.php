<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardApiController;
use App\Http\Controllers\Api\NeracaApiController;
use Illuminate\Support\Facades\Route;

// ==========================================================
// Publik — tanpa token, dipakai dashboard publik (grafik/tabel/bar chart)
// ==========================================================
Route::prefix('dashboard')->group(function () {
    Route::get('/grafik', [DashboardApiController::class, 'grafik']);
    Route::get('/bar-chart', [DashboardApiController::class, 'barChart']);
    Route::get('/tabel', [DashboardApiController::class, 'tabel']);
    Route::get('/komoditas', [DashboardApiController::class, 'komoditas']);
});

// ==========================================================
// Auth (Sanctum token)
// ==========================================================
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Data neraca sesuai role user yang login (admin/operator/verifikator)
    Route::prefix('neraca')->group(function () {
        Route::get('/grafik', [NeracaApiController::class, 'grafik']);
        Route::get('/bar-chart', [NeracaApiController::class, 'barChart']);
        Route::get('/tabel', [NeracaApiController::class, 'tabel']);
    });
});