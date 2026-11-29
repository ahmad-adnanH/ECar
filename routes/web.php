<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\WebAdminEnhancementsController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AdminReportsAndSupportController;
use App\Http\Controllers\EvPortalController;
use App\Http\Controllers\StationOperationController;
use App\Http\Controllers\WebAuthOtpController;

Route::get('/', function () {
    return redirect()->route('login');
});

if (file_exists(__DIR__.'/auth.php')) {
    require __DIR__.'/auth.php';
}

// مسارات الزوار: إجبار التسجيل واستعادة كلمة المرور على المرور عبر رمز البريد (OTP)
Route::get('/register', [WebAuthOtpController::class, 'showRegisterOtpForm'])->name('register');
Route::post('/register', [WebAuthOtpController::class, 'sendRegisterOtp']);
Route::get('/register-otp', [WebAuthOtpController::class, 'showRegisterOtpForm'])->name('register.otp.form');
Route::post('/register-otp/send', [WebAuthOtpController::class, 'sendRegisterOtp'])->name('register.otp.send');
Route::post('/register-otp/verify', [WebAuthOtpController::class, 'verifyAndRegister'])->name('register.otp.verify');

Route::get('/forgot-password', [WebAuthOtpController::class, 'showForgotForm'])->name('password.request');
Route::post('/forgot-password', [WebAuthOtpController::class, 'sendResetOtpCode']);
Route::get('/forgot-password-code', [WebAuthOtpController::class, 'showForgotForm'])->name('password.otp.request');
Route::post('/forgot-password-code', [WebAuthOtpController::class, 'sendResetOtpCode'])->name('password.otp.send');
Route::post('/reset-password-code', [WebAuthOtpController::class, 'resetPasswordWithOtp'])->name('password.otp.update');

// المسارات المحمية (تتطلب تسجيل الدخول)
Route::middleware(['auth'])->group(function () {
    // إدارة الأدوار والصلاحيات (RBAC)
    Route::get('/roles', [WebAdminEnhancementsController::class, 'rolesPage'])->name('roles.page');
    Route::post('/roles', [WebAdminEnhancementsController::class, 'storeRole'])->name('roles.store');
    Route::put('/roles/{id}', [WebAdminEnhancementsController::class, 'updateRole'])->name('roles.update');
    Route::delete('/roles/{id}', [WebAdminEnhancementsController::class, 'destroyRole'])->name('roles.destroy');
    Route::post('/permissions', [WebAdminEnhancementsController::class, 'storePermission'])->name('permissions.store');

    // إدارة المدفوعات والاسترداد والتقييمات
    Route::get('/payments', [WebAdminEnhancementsController::class, 'paymentsPage'])->name('payments.page');
    Route::post('/payments/{id}/refund', [WebAdminEnhancementsController::class, 'refundPayment'])->name('payments.refund');
    Route::get('/reviews', [WebAdminEnhancementsController::class, 'reviewsPage'])->name('reviews.page');

    // تحديث تذاكر الدعم وإلغاء الحجز إدارياً وبيانات المخططات البيانية
    Route::put('/tickets/{id}/manage', [WebAdminEnhancementsController::class, 'updateTicket'])->name('admin.tickets.update');
    Route::post('/reservations/{id}/cancel-admin', [WebAdminEnhancementsController::class, 'cancelReservationAdmin'])->name('admin.reservations.cancel');
    Route::get('/dashboard/charts-data', [WebAdminEnhancementsController::class, 'dashboardChartsData'])->name('dashboard.charts');

    // لوحة التحكم والتسعير العام
    Route::get('/dashboard', [AdminDashboardController::class, 'dashboardPage'])->name('dashboard');
    Route::post('/pricing/update', [AdminDashboardController::class, 'updatePricing'])->name('pricing.update');

    // إدارة المحطات
    Route::get('/stations', [AdminDashboardController::class, 'stationsPage'])->name('stations.page');
    Route::post('/stations', [AdminDashboardController::class, 'storeStation'])->name('admin.stations.store');
    Route::get('/stations/{id}/edit', [AdminDashboardController::class, 'editStationPage'])->name('stations.edit');
    Route::put('/stations/{id}', [AdminDashboardController::class, 'updateStation'])->name('admin.stations.update');
    Route::delete('/stations/{id}', [AdminDashboardController::class, 'destroyStation'])->name('admin.stations.destroy');

    // إدارة الشواحن والعمليات الميدانية عليها
    Route::get('/chargers', [AdminDashboardController::class, 'chargersPage'])->name('chargers.page');
    Route::post('/chargers', [StationOperationController::class, 'storeCharger'])->name('admin.chargers.store');
    Route::post('/chargers/{id}/status', [StationOperationController::class, 'updateChargerStatus'])->name('manager.chargers.status');

    // إدارة الحجوزات وجلسات الشحن (عرض + عمليات المدير)
    Route::get('/reservations', [AdminDashboardController::class, 'reservationsPage'])->name('reservations.page');
    Route::post('/reservations/{id}/start', [StationOperationController::class, 'startCharging'])->name('manager.reservations.start');
    Route::post('/reservations/{id}/noshow', [StationOperationController::class, 'markNoShow'])->name('manager.reservations.noshow');

    Route::get('/sessions', [AdminDashboardController::class, 'sessionsPage'])->name('sessions.page');
    Route::post('/sessions/{id}/stop', [StationOperationController::class, 'stopCharging'])->name('manager.sessions.stop');
    Route::post('/sessions/{id}/departure', [StationOperationController::class, 'confirmDeparture'])->name('manager.sessions.departure');

    // إدارة المستخدمين وتعبئة المحافظ وتصفير الغياب
    Route::get('/users', [AdminDashboardController::class, 'usersPage'])->name('users.page');
    Route::get('/users/create', [AdminDashboardController::class, 'createUserPage'])->name('users.create');
    Route::post('/users', [AdminDashboardController::class, 'storeUser'])->name('users.store');
    Route::get('/users/{id}/edit', [AdminDashboardController::class, 'editUserPage'])->name('users.edit');
    Route::put('/users/{id}', [AdminDashboardController::class, 'updateUser'])->name('users.update');
    Route::post('/users/{id}/topup', [StationOperationController::class, 'adminTopupWallet'])->name('manager.users.topup');
    Route::post('/users/{id}/reset-noshow', [StationOperationController::class, 'resetUserNoShow'])->name('manager.users.reset');

    // التقارير، التذاكر، والإشعارات
    Route::get('/reports', [AdminReportsAndSupportController::class, 'reportsPage'])->name('reports.page');
    Route::get('/tickets', [AdminReportsAndSupportController::class, 'ticketsPage'])->name('tickets.page');
    Route::post('/tickets/{id}/reply', [AdminReportsAndSupportController::class, 'replyReport'])->name('admin.reports.reply');
    Route::get('/notifications', [AdminReportsAndSupportController::class, 'notificationsPage'])->name('notifications.page');
    Route::post('/notifications/send', [AdminReportsAndSupportController::class, 'sendNotification'])->name('notifications.send');
    Route::post('/notifications/read-all', [AdminReportsAndSupportController::class, 'markAllNotificationsRead'])->name('notifications.readAll');
    Route::post('/notifications/emergency', [AdminReportsAndSupportController::class, 'sendEmergencyBroadcast'])->name('notifications.emergency');

    // بوابة السائق الكهربائي (EV Portal)
    Route::prefix('ev-portal')->group(function () {
        Route::get('/', [EvPortalController::class, 'userPortal'])->name('user.portal');
        Route::put('/profile', [EvPortalController::class, 'updateProfile'])->name('user.profile.update');
        Route::delete('/account', [EvPortalController::class, 'deleteAccount'])->name('user.account.delete');

        // إدارة المركبات (إضافة، تعديل، حذف، تعيين كافتراضية)
        Route::post('/vehicles', [EvPortalController::class, 'storeVehicle'])->name('user.vehicles.store');
        Route::put('/vehicles/{id}', [EvPortalController::class, 'updateVehicle'])->name('user.vehicles.update');
        Route::delete('/vehicles/{id}', [EvPortalController::class, 'destroyVehicle'])->name('user.vehicles.destroy');
        Route::post('/vehicles/{id}/default', [EvPortalController::class, 'setDefaultVehicle'])->name('user.vehicles.default');

        // الحجوزات وجلسات الشحن والدفع
        Route::post('/reservations', [EvPortalController::class, 'storeReservation'])->name('user.reservations.store');
        Route::post('/reservations/{id}/cancel', [EvPortalController::class, 'cancelReservation'])->name('user.reservations.cancel');
        Route::post('/sessions/{id}/simulate', [EvPortalController::class, 'simulateSession'])->name('user.sessions.simulate');
        Route::post('/sessions/{id}/user-stop', [EvPortalController::class, 'userStopSession'])->name('user.sessions.stop');
        Route::post('/sessions/{id}/pay', [EvPortalController::class, 'paySession'])->name('user.sessions.pay');
        Route::post('/wallet/deposit', [EvPortalController::class, 'depositWallet'])->name('user.wallet.deposit');

        // المفضلة، التقييمات، وتذاكر الدعم الفني
        Route::post('/favorites/{stationId}/toggle', [EvPortalController::class, 'toggleFavoriteStation'])->name('user.favorites.toggle');
        Route::post('/reviews', [EvPortalController::class, 'storeReview'])->name('user.reviews.store');
        Route::post('/tickets', [EvPortalController::class, 'storeTicket'])->name('user.tickets.store');
    });
});
