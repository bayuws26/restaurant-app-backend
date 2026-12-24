<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\WaitressController;
use App\Http\Controllers\Api\RestaurantTableController;
use App\Http\Controllers\Api\RestaurantSettingController;

// Endpoint Cek Kesehatan Server
Route::get('/health-check', function () {
    return response()->json([
        'status' => 'success',
        'message' => 'Laravel 11 REST API berjalan normal.',
        'timestamp' => now()->toDateTimeString()
    ]);
});

// Endpoint Publik Profil Restoran (untuk Login, Navbar, dan Favicon)
Route::get('/settings', [RestaurantSettingController::class, 'show']);

// Endpoint Publik Autentikasi (Maksimal 5 percobaan per menit)
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');

// Endpoint Terproteksi Sanctum
Route::middleware(['auth:sanctum', 'idle.timeout'])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // --- READ MASTER DATA & ORDER (Semua staf terautentikasi) ---
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/menus', [MenuController::class, 'index']);
    Route::get('/menus/{menu}', [MenuController::class, 'show']);
    Route::get('/tables', [RestaurantTableController::class, 'index']);
    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);

    // --- PEMESANAN MAKANAN (Waitress & Manager) ---
    Route::middleware('role:waitress,manager')->group(function () {
        Route::get('/waitress/init', [WaitressController::class, 'init']);
        Route::post('/orders', [OrderController::class, 'store']);
        Route::patch('/orders/{order}/transfer-table', [OrderController::class, 'transferTable']);
        Route::patch('/orders/{order}/cancel', [OrderController::class, 'cancel']);
    });

    // --- PENGELOLAAN DAPUR / KITCHEN DISPLAY (Khusus Chef) ---
    Route::middleware('role:chef')->group(function () {
        Route::patch('/orders/{order}/prepare', [OrderController::class, 'markAsPrepared']);
    });

    // --- PEMBAYARAN KASIR (Cashier & Manager) ---
    Route::middleware('role:cashier,manager')->group(function () {
        Route::get('/payments', [PaymentController::class, 'index']);
        Route::post('/orders/{order}/pay', [PaymentController::class, 'store']);
        Route::patch('/orders/{order}/items/{item}/void', [PaymentController::class, 'voidItem']);
        Route::post('/orders/{order}/items/{item}/refund', [PaymentController::class, 'refundItem']);
    });

    // --- MANAGE MASTER DATA & USER (Khusus Manager) ---
    Route::middleware('role:manager')->group(function () {
        // Dashboard & Laporan Penjualan
        Route::get('/reports/dashboard', [ReportController::class, 'dashboard']);

        // Kategori
        Route::post('/categories', [CategoryController::class, 'store']);
        Route::put('/categories/{category}', [CategoryController::class, 'update']);
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);

        // Menu
        Route::post('/menus', [MenuController::class, 'store']);
        Route::put('/menus/{menu}', [MenuController::class, 'update']);
        Route::patch('/menus/{menu}/toggle-availability', [MenuController::class, 'toggleAvailability']);
        Route::delete('/menus/{menu}', [MenuController::class, 'destroy']);

        // Meja
        Route::post('/tables', [RestaurantTableController::class, 'store']);
        Route::put('/tables/{table}', [RestaurantTableController::class, 'update']);
        Route::delete('/tables/{table}', [RestaurantTableController::class, 'destroy']);

        // Manajemen Staf atau User
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::put('/users/{user}', [UserController::class, 'update']);

        // CMS Profil & Logo Restoran (Pakai POST agar upload file multipart/form-data berjalan)
        Route::post('/settings', [RestaurantSettingController::class, 'update']);
    });
});