<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: customer/backend/routes/api.php
 * - Thuộc: Phân hệ Customer Website (Đặt vé trực tuyến, VietQR–SePay, VNPAY & Aurora AI) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: bookings, showtimes, movies, theaters, seats
 * - Dịch vụ / Thư viện tích hợp: OAuth 2.0 (Google/Facebook)
 */

use App\Http\Controllers\CustomerController;
use Illuminate\Support\Facades\Route;

Route::middleware('web')->group(function (): void {
    Route::get('/me', [CustomerController::class, 'me']);
    Route::get('/movies', [CustomerController::class, 'movies']);
    Route::get('/movies/{movie}', [CustomerController::class, 'movieDetail']);
    Route::get('/theaters', [CustomerController::class, 'theaters']);
    Route::get('/showtimes', [CustomerController::class, 'showtimes']);
    Route::get('/showtimes/{showtime}/seats', [CustomerController::class, 'seats']);
    Route::post('/bookings', [CustomerController::class, 'createBooking']);
    Route::get('/oauth/start', [CustomerController::class, 'oauthStart']);
    Route::get('/oauth/status', [CustomerController::class, 'oauthStatus']);
    Route::get('/oauth/callback', [CustomerController::class, 'oauthCallback']);
    Route::post('/register', [CustomerController::class, 'register']);
    Route::post('/login', [CustomerController::class, 'login']);
    Route::post('/logout', [CustomerController::class, 'logout']);
    Route::options('/{any}', fn () => response('', 204))->where('any', '.*');

    // ── Mascot 3D System ────────────────────────────────────────────────────
    Route::get('/mascot/config',  [CustomerController::class, 'mascotConfig']);
    Route::post('/mascot/config', [CustomerController::class, 'mascotConfigSave']);
    Route::get('/mascot/stats',   [CustomerController::class, 'mascotStats']);
    Route::post('/mascot/event',  [CustomerController::class, 'mascotEvent']);
});
