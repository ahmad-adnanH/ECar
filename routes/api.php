<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\AdminManagementApiController;
use App\Http\Controllers\Api\ChargingAndPaymentApiController;
use App\Http\Controllers\Api\EvUserDetailsApiController;
use App\Http\Controllers\Api\ProfileAndVehicleApiController;
use App\Http\Controllers\Api\RbacApiController;
use App\Http\Controllers\Api\ReservationApiController;
use App\Http\Controllers\Api\StationChargerApiController;
use App\Http\Controllers\Api\SupportAndReportingApiController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ReviewController;

/*
|--------------------------------------------------------------------------
| API Routes - ECar Syria Platform (Complete SRS + RBAC)
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // --- 1. مصادقة مستخدمي السيارات (EV Users Authentication) ---
    Route::prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register']);
        Route::post('login', [AuthController::class, 'login']);
        Route::post('verify-otp', [ProfileAndVehicleApiController::class, 'verifyOtp']);
        Route::post('resend-otp', [ProfileAndVehicleApiController::class, 'resendOtp']);
        Route::post('forgot-password', [ProfileAndVehicleApiController::class, 'sendResetOtp']);
        Route::post('reset-password', [ProfileAndVehicleApiController::class, 'resetPasswordWithOtp']);

        Route::middleware(['auth:api', 'check.status'])->group(function () {
            Route::get('me', [AuthController::class, 'me']);
            Route::post('logout', [AuthController::class, 'logout']);
        });
    });

    // --- 2. مصادقة الإدارة (Admin / Support / Station Manager Authentication) ---
    Route::prefix('admin/auth')->group(function () {
        Route::post('login', [AdminAuthController::class, 'login']);
        Route::post('forgot-password', [ProfileAndVehicleApiController::class, 'sendResetOtp']);
        Route::post('reset-password', [ProfileAndVehicleApiController::class, 'resetPasswordWithOtp']);

        Route::middleware(['auth:api', 'check.status'])->group(function () {
            Route::get('me', [AdminAuthController::class, 'me']);
            Route::post('logout', [AdminAuthController::class, 'logout']);
        });
    });

    // --- 3. المحطات والإحداثيات والبحث المتقدم والترتيب (عام ومفتوح) ---
    Route::get('stations', [EvUserDetailsApiController::class, 'stations']);
    Route::get('stations/{id}', [EvUserDetailsApiController::class, 'stationDetails']);
    Route::get('stations/{stationId}/chargers', [StationChargerApiController::class, 'stationChargers']);

    // --- 4. العمليات المحمية لمستخدمي السيارات (EV Users Protected APIs) ---
    Route::middleware(['auth:api', 'check.status'])->group(function () {

        // الملف الشخصي وحذف الحساب (FR-005 -> FR-008)
        Route::get('profile', [AuthController::class, 'me']);
        Route::put('profile', [ProfileAndVehicleApiController::class, 'updateProfile']);
        Route::delete('profile', [ProfileAndVehicleApiController::class, 'deleteAccount']);

        // إدارة المركبات (CRUD + المركبة الافتراضية FR-017 -> FR-022)
        Route::get('vehicles', [ProfileAndVehicleApiController::class, 'vehicles']);
        Route::post('vehicles', [ProfileAndVehicleApiController::class, 'storeVehicle']);
        Route::get('vehicles/{id}', [EvUserDetailsApiController::class, 'showVehicle']);
        Route::put('vehicles/{id}', [ProfileAndVehicleApiController::class, 'updateVehicle']);
        Route::post('vehicles/{id}/default', [ProfileAndVehicleApiController::class, 'setDefaultVehicle']);
        Route::delete('vehicles/{id}', [ProfileAndVehicleApiController::class, 'destroyVehicle']);

        // فلترة الشواحن والحجوزات الذكية المعتمدة على الطاقة
        Route::post('reservations/compatible-chargers', [ReservationApiController::class, 'compatibleChargers']);
        Route::post('reservations/estimate', [ReservationApiController::class, 'calculateEstimation']);
        Route::get('reservations', [ReservationApiController::class, 'reservations']);
        Route::post('reservations', [ReservationApiController::class, 'storeReservation']);
        Route::get('reservations/{id}', [ReservationApiController::class, 'showReservation']);
        Route::post('reservations/{id}/cancel', [ReservationApiController::class, 'cancelReservation']);
        Route::delete('reservations/{id}', [ReservationApiController::class, 'cancelReservation']);

        // جلسات الشحن و User Stop
        Route::get('charging/active', [ChargingAndPaymentApiController::class, 'activeSession']);
        Route::get('charging/history', [ChargingAndPaymentApiController::class, 'chargingHistory']);
        Route::get('charging/{id}', [EvUserDetailsApiController::class, 'showSession']);
        Route::post('charging/simulate/{sessionId}', [ChargingAndPaymentApiController::class, 'simulateSession']);
        Route::post('charging/sessions/{sessionId}/user-stop', [ChargingAndPaymentApiController::class, 'userStopSession']);

        // المدفوعات والمحفظة الإلكترونية
        Route::post('payments/process', [ChargingAndPaymentApiController::class, 'processPayment']);
        Route::get('payments/my', [ChargingAndPaymentApiController::class, 'myPayments']);
        Route::get('payments/{id}', [EvUserDetailsApiController::class, 'showPayment']);
        Route::get('wallet', [ChargingAndPaymentApiController::class, 'walletInfo']);
        Route::get('wallet/transactions', [EvUserDetailsApiController::class, 'walletTransactions']);
        Route::post('wallet/deposit', [ChargingAndPaymentApiController::class, 'depositWallet']);

        // المفضلة والتقييمات (BR-012) والشكاوى (Support Tickets)
        Route::get('favorites', [SupportAndReportingApiController::class, 'favorites']);
        Route::post('favorites/{stationId}/toggle', [SupportAndReportingApiController::class, 'toggleFavorite']);
        Route::get('stations/{stationId}/reviews', [SupportAndReportingApiController::class, 'stationReviews']);
        Route::post('reviews', [SupportAndReportingApiController::class, 'storeReview']);
        Route::delete('reviews/{stationId}', [ReviewController::class, 'destroy']);
        Route::get('tickets', [SupportAndReportingApiController::class, 'myTickets']);
        Route::post('tickets', [SupportAndReportingApiController::class, 'storeTicket']);
        Route::get('tickets/{id}', [EvUserDetailsApiController::class, 'showTicket']);

        // الإشعارات
        Route::post('notifications/token', [NotificationController::class, 'storeToken']);
        Route::get('notifications', [SupportAndReportingApiController::class, 'notifications']);
        Route::put('notifications/{id}/read', [SupportAndReportingApiController::class, 'markNotificationRead']);
        Route::post('notifications/read-all', [SupportAndReportingApiController::class, 'markAllNotificationsRead']);
    });

    // --- 5. مسارات الإدارة المحمية (Admin & Station Manager Dashboard APIs) ---
    Route::middleware(['auth:api', 'check.status', 'admin'])->prefix('admin')->group(function () {

        // إحصائيات لوحة التحكم والتقارير
        Route::get('dashboard/stats', [SupportAndReportingApiController::class, 'dashboardStats'])->middleware('permission:reports.view');
        Route::get('reports', [SupportAndReportingApiController::class, 'reports'])->middleware('permission:reports.view');

        // إدارة المستخدمين وحسابات الإدارة (ADM-001 -> ADM-006)
        Route::get('users', [AdminManagementApiController::class, 'usersIndex'])->middleware('permission:users.view');
        Route::get('users/{id}', [AdminManagementApiController::class, 'showUser'])->middleware('permission:users.view');
        Route::patch('users/{id}/status', [AdminManagementApiController::class, 'updateUserStatus'])->middleware('permission:users.update');
        Route::post('users/{userId}/reset-noshow', [ReservationApiController::class, 'resetUserNoShow'])->middleware('permission:users.update|reservations.update');

        Route::get('admins', [RbacApiController::class, 'adminsIndex'])->middleware('permission:users.view');
        Route::post('admins', [RbacApiController::class, 'storeAdmin'])->middleware('permission:users.create');
        Route::patch('admins/{id}/roles', [RbacApiController::class, 'updateAdminRoles'])->middleware('permission:users.update');
        Route::delete('admins/{id}', [RbacApiController::class, 'destroyAdmin'])->middleware('permission:users.delete');

        // إدارة الأدوار والصلاحيات (RBAC - Spatie Permission)
        Route::get('permissions', [RbacApiController::class, 'permissionsIndex'])->middleware('permission:roles.view');
        Route::post('permissions', [AdminManagementApiController::class, 'storePermission'])->middleware('permission:roles.create');
        Route::get('roles', [RbacApiController::class, 'rolesIndex'])->middleware('permission:roles.view');
        Route::post('roles', [RbacApiController::class, 'storeRole'])->middleware('permission:roles.create');
        Route::patch('roles/{id}', [RbacApiController::class, 'updateRole'])->middleware('permission:roles.update');
        Route::delete('roles/{id}', [RbacApiController::class, 'destroyRole'])->middleware('permission:roles.delete');

        // إدارة المحطات والشواحن والمقابس (ADM-007 -> ADM-013, FR-034 -> FR-041)
        Route::post('stations', [StationChargerApiController::class, 'storeStation'])->middleware('permission:stations.create');
        Route::put('stations/{id}', [StationChargerApiController::class, 'updateStation'])->middleware('permission:stations.update');
        Route::delete('stations/{id}', [StationChargerApiController::class, 'destroyStation'])->middleware('permission:stations.delete');

        Route::post('chargers', [StationChargerApiController::class, 'storeCharger'])->middleware('permission:chargers.create');
        Route::put('chargers/{id}', [AdminManagementApiController::class, 'updateCharger'])->middleware('permission:chargers.update');
        Route::put('chargers/{id}/status', [StationChargerApiController::class, 'updateChargerStatus'])->middleware('permission:chargers.update');
        Route::delete('chargers/{id}', [AdminManagementApiController::class, 'destroyCharger'])->middleware('permission:chargers.delete');

        Route::post('chargers/{chargerId}/connectors', [AdminManagementApiController::class, 'storeConnector'])->middleware('permission:chargers.create');
        Route::put('connectors/{id}', [AdminManagementApiController::class, 'updateConnector'])->middleware('permission:chargers.update');
        Route::delete('connectors/{id}', [AdminManagementApiController::class, 'destroyConnector'])->middleware('permission:chargers.delete');

        // إدارة الحجوزات وجلسات الشحن (ADM-014 -> ADM-023)
        Route::get('reservations', [AdminManagementApiController::class, 'reservationsIndex'])->middleware('permission:reservations.view');
        Route::post('reservations/{id}/cancel', [AdminManagementApiController::class, 'cancelReservationAdmin'])->middleware('permission:reservations.update');
        Route::post('reservations/{id}/mark-noshow', [ReservationApiController::class, 'markNoShow'])->middleware('permission:reservations.update');
        Route::post('reservations/{reservationId}/start-charging', [ChargingAndPaymentApiController::class, 'startCharging'])->middleware('permission:sessions.create');

        Route::get('sessions', [AdminManagementApiController::class, 'sessionsIndex'])->middleware('permission:sessions.view');
        Route::get('sessions/needing-stop', [ChargingAndPaymentApiController::class, 'sessionsNeedingStop'])->middleware('permission:sessions.view');
        Route::post('charging/sessions/{sessionId}/stop', [ChargingAndPaymentApiController::class, 'stopCharging'])->middleware('permission:sessions.update');
        Route::post('charging/sessions/{sessionId}/departure', [ChargingAndPaymentApiController::class, 'confirmDeparture'])->middleware('permission:sessions.update');

        // المدفوعات، الاسترداد، تعبئة المحفظة، والتسعير (ADM-024 -> ADM-028, FR-072 -> FR-090)
        Route::get('payments', [AdminManagementApiController::class, 'paymentsIndex'])->middleware('permission:payments.view');
        Route::post('payments/{id}/refund', [AdminManagementApiController::class, 'refundPayment'])->middleware('permission:payments.update');
        Route::post('wallet/topup/{userId}', [ChargingAndPaymentApiController::class, 'adminTopupWallet'])->middleware('permission:payments.create');
        Route::post('pricing', [ChargingAndPaymentApiController::class, 'updatePricing'])->middleware('permission:pricing.update');

        // التقييمات، تذاكر الدعم، والإشعارات (FR-100, ADM-029 -> ADM-037)
        Route::get('reviews', [AdminManagementApiController::class, 'reviewsIndex'])->middleware('permission:stations.view');
        Route::get('tickets', [SupportAndReportingApiController::class, 'allTickets'])->middleware('permission:tickets.view');
        Route::patch('tickets/{id}', [AdminManagementApiController::class, 'updateTicket'])->middleware('permission:tickets.update');
        Route::post('tickets/{id}/reply', [SupportAndReportingApiController::class, 'replyTicket'])->middleware('permission:tickets.update');
        Route::post('notifications/send', [AdminManagementApiController::class, 'sendTargetedNotification'])->middleware('permission:users.view');
        Route::post('notifications/broadcast', [SupportAndReportingApiController::class, 'sendEmergencyBroadcast'])->middleware('permission:reports.view');
    });

});
