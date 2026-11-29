<?php

namespace App\Http\Controllers;

use App\Models\ChargingSession;
use App\Models\Payment;
use App\Models\Report;
use App\Models\Reservation;
use App\Models\Review;
use App\Models\Station;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\ChargingAutomationService;
use App\Services\FCMService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class WebAdminEnhancementsController extends Controller
{
    private function isSuperAdmin(): bool
    {
        $user = auth()->user();

        return $user && (
            ((int) $user->getRawOriginal('is_admin') === 2) ||
            in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com']) ||
            (method_exists($user, 'hasRole') && $user->hasRole('super-admin'))
        );
    }

    private function isManagerOrSuperAdmin(): bool
    {
        $user = auth()->user();

        return $user && (
            ((int) $user->getRawOriginal('is_admin') >= 1) ||
            in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com']) ||
            (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super-admin', 'station-manager', 'support-staff']))
        );
    }

    private function isSupportOrSuperAdmin(): bool
    {
        $user = auth()->user();

        return $this->isSuperAdmin() || ($user && method_exists($user, 'hasRole') && $user->hasRole('support-staff'));
    }

    private function getManagerStationId(): ?int
    {
        if ($this->isSuperAdmin()) {
            return null;
        }
        $user = auth()->user();

        return ($user && (int) $user->getRawOriginal('is_admin') === 1 && $user->station_id)
            ? (int) $user->station_id
            : -1;
    }

    // =========================================================================
    // 1. إدارة الأدوار والصلاحيات (RBAC Web UI - FR-009 -> FR-014)
    // =========================================================================

    public function rolesPage()
    {
        if (!$this->isSuperAdmin()) {
            return redirect()->route('dashboard')->with('error', 'إدارة الأدوار والصلاحيات مخصصة للمشرف العام فقط.');
        }

        $roles = Role::with('permissions')->orderBy('id')->get();
        $permissionsGrouped = Permission::orderBy('name')->get()->groupBy(function ($perm) {
            return explode('.', $perm->name)[0] ?? 'general';
        });
        $fixedRoles = ['super-admin', 'station-manager', 'support-staff', 'ev-user'];

        return view('roles', compact('roles', 'permissionsGrouped', 'fixedRoles'));
    }

    public function storeRole(Request $request)
    {
        if (!$this->isSuperAdmin()) {
            return back()->with('error', 'غير مصرح لك بإنشاء الأدوار.');
        }

        $request->validate([
            'name'          => 'required|string|max:100|unique:roles,name',
            'permissions'   => 'required|array|min:1',
            'permissions.*' => 'string|exists:permissions,name',
        ], [
            'name.unique'          => 'اسم الدور موجود مسبقاً.',
            'permissions.required' => 'يرجى تحديد صلاحية واحدة على الأقل.',
        ]);

        $role = Role::create([
            'name'       => trim($request->name),
            'guard_name' => 'web',
        ]);
        $role->syncPermissions($request->permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return redirect()->route('roles.page')->with('success', "تم إنشاء الدور ({$role->name}) وربط صلاحياته بنجاح.");
    }

    public function updateRole(Request $request, $id)
    {
        if (!$this->isSuperAdmin()) {
            return back()->with('error', 'غير مصرح لك بتعديل الأدوار.');
        }

        $role = Role::findOrFail($id);
        $fixedRoles = ['super-admin', 'station-manager', 'support-staff', 'ev-user'];

        $request->validate([
            'name'          => 'required|string|max:100|unique:roles,name,' . $role->id,
            'permissions'   => 'required|array|min:1',
            'permissions.*' => 'string|exists:permissions,name',
        ]);

        if (!in_array($role->name, $fixedRoles, true)) {
            $role->update(['name' => trim($request->name)]);
        }

        $role->syncPermissions($request->permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return redirect()->route('roles.page')->with('success', "تم تحديث صلاحيات الدور ({$role->name}) بنجاح.");
    }

    public function destroyRole($id)
    {
        if (!$this->isSuperAdmin()) {
            return back()->with('error', 'غير مصرح لك بحذف الأدوار.');
        }

        $role = Role::findOrFail($id);
        $fixedRoles = ['super-admin', 'station-manager', 'support-staff', 'ev-user'];

        if (in_array($role->name, $fixedRoles, true)) {
            return back()->with('error', 'لا يمكن حذف الأدوار الأساسية الافتراضية في النظام.');
        }

        $hasUsers = DB::table('model_has_roles')->where('role_id', $role->id)->exists();
        if ($hasUsers) {
            return back()->with('error', 'لا يمكن حذف الدور لوجود مستخدمين مرتبطين به حالياً (FR-012).');
        }

        $role->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return redirect()->route('roles.page')->with('success', 'تم حذف الدور المخصص بنجاح.');
    }

    public function storePermission(Request $request)
    {
        if (!$this->isSuperAdmin()) {
            return back()->with('error', 'غير مصرح لك بإنشاء الصلاحيات.');
        }

        $request->validate([
            'name' => 'required|string|max:100|unique:permissions,name',
        ]);

        Permission::create([
            'name'       => trim($request->name),
            'guard_name' => 'web',
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return redirect()->route('roles.page')->with('success', 'تمت إضافة الصلاحية الجديدة بنجاح.');
    }

    // =========================================================================
    // 2. إدارة المدفوعات والاسترداد وحركات المحفظة (ADM-024 -> ADM-028)
    // =========================================================================

    public function paymentsPage(Request $request)
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بالدخول.');
        }

        $managerStationId = $this->getManagerStationId();

        $paymentsQuery = Payment::with(['user', 'session.reservation.station', 'session.reservation.charger'])
            ->orderBy('id', 'desc');

        if ($managerStationId !== null && $managerStationId > 0) {
            $paymentsQuery->whereHas('session.reservation', fn ($q) => $q->where('station_id', $managerStationId));
        }

        if ($request->filled('status')) {
            $paymentsQuery->where('status', $request->status);
        }

        if ($request->filled('payment_method')) {
            $paymentsQuery->where('payment_method', $request->payment_method);
        }

        $payments = $paymentsQuery->paginate(15)->withQueryString();

        $walletTransactions = WalletTransaction::with('wallet.user')
            ->latest()
            ->take(30)
            ->get();

        $totals = [
            'paid'     => Payment::where('status', 'Paid')->sum('total_amount'),
            'pending'  => Payment::where('status', 'Pending')->sum('total_amount'),
            'failed'   => Payment::where('status', 'Failed')->count(),
            'refunded' => Payment::where('status', 'Refunded')->sum('total_amount'),
        ];

        return view('payments', compact('payments', 'walletTransactions', 'totals'));
    }

    public function refundPayment(Request $request, $id)
    {
        if (!$this->isSuperAdmin()) {
            return back()->with('error', 'تنفيذ الاسترداد المالي مخصص للمشرف العام فقط.');
        }

        $payment = Payment::findOrFail($id);

        if ($payment->status !== 'Paid') {
            return back()->with('error', 'لا يمكن استرداد دفعة ليست في حالة Paid.');
        }

        DB::beginTransaction();
        try {
            if ($payment->payment_method === 'Wallet') {
                $wallet = Wallet::firstOrCreate(['user_id' => $payment->user_id], ['balance' => 0]);
                $wallet->balance += $payment->total_amount;
                $wallet->save();

                WalletTransaction::create([
                    'wallet_id'     => $wallet->id,
                    'type'          => 'Refund',
                    'amount'        => $payment->total_amount,
                    'balance_after' => $wallet->balance,
                    'reference'     => 'استرداد فاتورة #' . $payment->id,
                ]);
            }

            $payment->update(['status' => 'Refunded']);
            DB::commit();

            FCMService::sendAndSave(
                $payment->user_id,
                '💸 تم استرداد مبلغ الدفع (Refund)',
                'تمت إعادة مبلغ ' . number_format($payment->total_amount) . ' ل.س الخاص بالفاتورة #' . $payment->id . '.',
                'PaymentSuccessful',
                true
            );

            return back()->with('success', 'تم استرداد المبلغ وتحديث حالة الفاتورة إلى Refunded بنجاح.');
        } catch (\Throwable $e) {
            DB::rollBack();
            return back()->with('error', 'فشلت عملية الاسترداد: ' . $e->getMessage());
        }
    }

    // =========================================================================
    // 3. استعراض تقييمات المحطات (FR-100)
    // =========================================================================

    public function reviewsPage(Request $request)
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بالدخول.');
        }

        $managerStationId = $this->getManagerStationId();
        $stations = ($managerStationId !== null && $managerStationId > 0)
            ? Station::where('id', $managerStationId)->get()
            : Station::orderBy('name')->get();

        $query = Review::with(['user', 'station'])->latest();

        if ($managerStationId !== null && $managerStationId > 0) {
            $query->where('station_id', $managerStationId);
        } elseif ($request->filled('station_id')) {
            $query->where('station_id', $request->station_id);
        }

        $reviews = $query->paginate(15)->withQueryString();

        return view('reviews', compact('reviews', 'stations'));
    }

    // =========================================================================
    // 4. تحديث حالة/توزيع تذاكر الدعم وإلغاء الحجز إدارياً (ADM-017, ADM-030)
    // =========================================================================

    public function updateTicket(Request $request, $id)
    {
        if (!$this->isSupportOrSuperAdmin()) {
            return back()->with('error', 'غير مصرح لك بتحديث تذاكر الدعم.');
        }

        $request->validate([
            'status'      => 'required|in:Open,In Progress,Resolved,Closed,pending,replied',
            'assigned_to' => 'nullable|exists:users,id',
            'admin_reply' => 'nullable|string|max:2000',
        ]);

        $ticket = Report::findOrFail($id);
        $ticket->update([
            'status'      => $request->status,
            'assigned_to' => $request->assigned_to ?: $ticket->assigned_to,
            'admin_reply' => $request->filled('admin_reply') ? $request->admin_reply : $ticket->admin_reply,
        ]);

        FCMService::sendAndSave(
            $ticket->user_id,
            '🎫 تحديث حالة تذكرة الدعم #' . $ticket->id,
            'أصبحت حالة تذكرتك الآن: ' . $ticket->status . ($request->filled('admin_reply') ? " — الرد: {$request->admin_reply}" : ''),
            'TicketUpdated',
            true
        );

        return back()->with('success', 'تم تحديث حالة التذكرة وتوجيهها بنجاح.');
    }

    public function cancelReservationAdmin(Request $request, $id)
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return back()->with('error', 'غير مصرح لك بإلغاء الحجز.');
        }

        $reservation = Reservation::findOrFail($id);
        $managerStationId = $this->getManagerStationId();

        if ($managerStationId !== null && $managerStationId > 0 && (int) $reservation->station_id !== $managerStationId) {
            return back()->with('error', 'لا يمكنك إلغاء حجز في محطة أخرى.');
        }

        if ($reservation->status !== 'Confirmed') {
            return back()->with('error', 'لا يمكن إلغاء هذا الحجز.');
        }

        $reason = $request->input('reason', 'AdminCancelled');
        $reservation->update([
            'status'              => 'Cancelled',
            'cancelled_by'        => 'Manager',
            'cancellation_reason' => $reason,
            'cancelled_at'        => Carbon::now(),
        ]);

        app(ChargingAutomationService::class)->releaseChargerIfNoOtherBookings((int) $reservation->charger_id);

        FCMService::sendAndSave(
            $reservation->user_id,
            '❌ تم إلغاء حجزك من قبل الإدارة',
            "تم إلغاء حجزك رقم #{$reservation->id}. السبب: {$reason}.",
            'ReservationCancelled',
            true
        );

        return back()->with('success', "تم إلغاء الحجز #{$reservation->id} وتحرير الشاحن.");
    }

    // =========================================================================
    // 5. بيانات المخططات البيانية للوحة التحكم (Chart.js JSON - SRS 7.21)
    // =========================================================================

    public function dashboardChartsData()
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $managerStationId = $this->getManagerStationId();
        $labels = [];
        $sessionsSeries = [];
        $revenueSeries = [];
        $energySeries = [];

        for ($i = 6; $i >= 0; $i--) {
            $day = Carbon::now()->subDays($i)->toDateString();
            $labels[] = $day;

            $sQuery = ChargingSession::whereDate('created_at', $day);
            $pQuery = Payment::where('status', 'Paid')->whereDate('created_at', $day);

            if ($managerStationId !== null && $managerStationId > 0) {
                $sQuery->whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId));
                $pQuery->whereHas('session.reservation', fn ($q) => $q->where('station_id', $managerStationId));
            }

            $sessionsSeries[] = (int) (clone $sQuery)->count();
            $energySeries[]   = round((float) (clone $sQuery)->sum('energy_delivered_kwh'), 2);
            $revenueSeries[]  = round((float) $pQuery->sum('total_amount'), 0);
        }

        $stationsQuery = Station::query();
        if ($managerStationId !== null && $managerStationId > 0) {
            $stationsQuery->where('id', $managerStationId);
        }

        $popularStations = $stationsQuery->get()->map(function ($st) {
            $count = ChargingSession::whereHas('reservation', fn ($q) => $q->where('station_id', $st->id))->count();
            return ['name' => $st->name, 'sessions' => $count];
        })->sortByDesc('sessions')->take(5)->values();

        return response()->json([
            'labels'           => $labels,
            'sessions'         => $sessionsSeries,
            'energy'           => $energySeries,
            'revenue'          => $revenueSeries,
            'popular_stations' => $popularStations,
        ]);
    }
}
