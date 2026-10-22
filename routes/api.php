<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\ChargingSessionController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\AuthController;

Route::get('/force-reverb', function () {
    try {
        // نطلب محرك Pusher السحابي بدلاً من Reverb المحلي
        $pusher = \Illuminate\Support\Facades\Broadcast::driver('pusher')->getPusher();

        $response = $pusher->trigger(
            ['charger.5'],
            'RemoteStartTransaction',
            ['message' => 'Testing Direct Trigger on Pusher']
        );

        return response()->json(['status' => 'نجاح الإرسال', 'response' => $response]);

    } catch (\Throwable $e) {
        return response()->json([
            'error' => 'الخطأ: ' . $e->getMessage()
        ], 500);
    }
});

// مسارات غير محمية (يمكن لأي شخص الوصول إليها)
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

// مسارات محمية (يجب إرسال التوكن للوصول إليها)
Route::middleware('auth:api')->group(function () {

    // مسارات الدفع والمحفظة
    Route::post('/payments/process', [PaymentController::class, 'process']);
    Route::post('/wallet/deposit', [PaymentController::class, 'deposit']);

    // مسارات جلسات الشحن
    Route::post('/sessions/{reservation_id}/start', [ChargingSessionController::class, 'start']);
    Route::get('/sessions/{session_id}/simulate', [ChargingSessionController::class, 'simulate']);
    Route::post('/sessions/{session_id}/stop', [ChargingSessionController::class, 'stop']);
    Route::post('/sessions/{session_id}/departure', [ChargingSessionController::class, 'departure']);
Route::post('/charger/{id}/start', [ChargingSessionController::class, 'remoteStart']);
    // مسارات جلسات الشحن


    // مسارات الحجوزات
    Route::post('/calculate-estimation', [ReservationController::class, 'calculateEstimation']);
    Route::post('/reservations', [ReservationController::class, 'store']);
    Route::get('/reservations', [ReservationController::class, 'index']);
    Route::get('/reservations/{id}', [ReservationController::class, 'show']);
    Route::post('/reservations/{id}/cancel', [ReservationController::class, 'cancel']);
});

