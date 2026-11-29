<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Charger;
use App\Models\ChargingSession;
use App\Models\Connector;
use App\Models\Payment;
use App\Models\Report;
use App\Models\Reservation;
use App\Models\Review;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\ChargingAutomationService;
use App\Services\FCMService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class AdminManagementApiController extends Controller
{
    private function successResponse(string $message, $data = [], int $status = 200)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ], $status);
    }

    private function errorResponse(string $message, int $status = 400, $errors = [])
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors'  => $errors,
        ], $status);
    }

    private function getManagerStationId(?User $user): ?int
    {
        if (!$user) {
            return -1;
        }
        $isSuper = ((int) $user->getRawOriginal('is_admin') === 2)
            || in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com'])
            || (method_exists($user, 'hasRole') && $user->hasRole('super-admin'));

        if ($isSuper) {
            return null;
        }

        if ((int) $user->getRawOriginal('is_admin') === 1 || (method_exists($user, 'hasRole') && $user->hasRole('station-manager'))) {
            return $user->station_id ? (int) $user->station_id : -1;
        }

        return null;
    }

    private function canManageStation(?User $user, ?int $stationId): bool
    {
        $managerStationId = $this->getManagerStationId($user);
        if ($managerStationId === null) {
            return true;
        }

        return $managerStationId > 0 && (int) $stationId === $managerStationId;
    }

    // --- 1. إنشاء صلاحية جديدة (FR-013) ---
    public function storePermission(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:100|unique:permissions,name',
        ]);

        $guard = config('auth.defaults.guard', 'web');
        $permission = Permission::create([
            'name'       => trim($request->name),
            'guard_name' => $guard,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse('تم إنشاء الصلاحية بنجاح.', $permission, 201);
    }

    // --- 2. إدارة المستخدمين (ADM-001 -> ADM-005) ---
    public function usersIndex(Request $request)
    {
        $query = User::with(['wallet', 'roles'])->orderBy('id', 'desc');

        if ($request->filled('search')) {
            $s = trim((string) $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('full_name', 'like', "%{$s}%")
                    ->orWhere('email', 'like', "%{$s}%")
                    ->orWhere('phone', 'like', "%{$s}%");
            });
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 15)));
        return $this->successResponse('تم جلب قائمة المستخدمين بنجاح.', $query->paginate($perPage));
    }

    public function showUser($id)
    {
        $user = User::with(['wallet', 'vehicles', 'roles', 'station'])->find($id);
        if (!$user) {
            return $this->errorResponse('المستخدم غير موجود.', 404);
        }

        return $this->successResponse('تم جلب تفاصيل المستخدم بنجاح.', $user);
    }

    public function updateUserStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:active,suspended,deleted',
        ]);

        $user = User::findOrFail($id);
        if ((int) $user->id === (int) $request->user()->id) {
            return $this->errorResponse('لا يمكنك تغيير حالة حسابك الحالي.', 400);
        }

        $user->update(['status' => $request->status]);

        return $this->successResponse("تم تحديث حالة المستخدم إلى ({$request->status}).", $user);
    }

    // --- 3. تعديل وحذف الشواحن وإدارة المقابس المتعددة (FR-035 -> FR-041) ---
    public function updateCharger(Request $request, $id)
    {
        $charger = Charger::findOrFail($id);

        if (!$this->canManageStation($request->user(), $charger->station_id)) {
            return $this->errorResponse('عذراً، لا تملك صلاحية تعديل شاحن في محطة أخرى.', 403);
        }

        $request->validate([
            'code'             => 'sometimes|string|max:100',
            'manufacturer'     => 'nullable|string|max:100',
            'model'            => 'nullable|string|max:100',
            'serial_number'    => 'nullable|string|max:100',
            'firmware_version' => 'nullable|string|max:50',
            'type'             => 'sometimes|in:AC,DC',
            'max_power_kw'     => 'sometimes|numeric|min:1',
            'status'           => 'sometimes|in:Available,Reserved,Busy,Charging Completed,Maintenance,OutOfService',
        ]);

        $charger->update($request->only([
            'code', 'manufacturer', 'model', 'serial_number', 'firmware_version', 'type', 'max_power_kw', 'status',
        ]));

        if ($request->filled('status') && in_array($request->status, ['Maintenance', 'OutOfService'])) {
            app(ChargingAutomationService::class)->cancelReservationsForUnavailableCharger($charger);
        }

        return $this->successResponse('تم تحديث بيانات الشاحن بنجاح.', $charger->load('connectors'));
    }

    public function destroyCharger(Request $request, $id)
    {
        $charger = Charger::findOrFail($id);

        if (!$this->canManageStation($request->user(), $charger->station_id)) {
            return $this->errorResponse('عذراً، لا تملك صلاحية حذف شاحن في محطة أخرى.', 403);
        }

        $hasActiveSession = ChargingSession::where('charging_status', 'InProgress')
            ->whereHas('reservation', fn ($q) => $q->where('charger_id', $charger->id))
            ->exists();

        if ($hasActiveSession) {
            return $this->errorResponse('لا يمكن حذف شاحن أثناء وجود جلسة شحن جارية عليه.', 400);
        }

        app(ChargingAutomationService::class)->cancelReservationsForUnavailableCharger($charger);
        $charger->delete();

        return $this->successResponse('تم حذف الشاحن بنجاح.');
    }

    public function storeConnector(Request $request, $chargerId)
    {
        $charger = Charger::findOrFail($chargerId);

        if (!$this->canManageStation($request->user(), $charger->station_id)) {
            return $this->errorResponse('غير مصرح لك بإضافة مقبس لهذا الشاحن.', 403);
        }

        $request->validate([
            'connector_number' => 'nullable|integer|min:1',
            'connector_type'   => 'required|in:Type 2,CCS2,CHAdeMO',
            'power_type'       => 'required|in:AC,DC',
            'max_power_kw'     => 'required|numeric|min:1',
            'status'           => 'nullable|in:Available,Busy,Maintenance,OutOfService',
        ]);

        $nextNum = $request->connector_number
            ?? ((int) Connector::where('charger_id', $charger->id)->max('connector_number') + 1);

        $connector = Connector::create([
            'charger_id'       => $charger->id,
            'connector_number' => $nextNum,
            'connector_type'   => $request->connector_type,
            'power_type'       => $request->power_type,
            'max_power_kw'     => $request->max_power_kw,
            'status'           => $request->input('status', 'Available'),
        ]);

        return $this->successResponse('تمت إضافة المقبس للشاحن بنجاح.', $connector, 201);
    }

    public function updateConnector(Request $request, $id)
    {
        $connector = Connector::with('charger')->findOrFail($id);

        if (!$this->canManageStation($request->user(), $connector->charger->station_id ?? null)) {
            return $this->errorResponse('غير مصرح لك بتعديل هذا المقبس.', 403);
        }

        $request->validate([
            'connector_type' => 'sometimes|in:Type 2,CCS2,CHAdeMO',
            'power_type'     => 'sometimes|in:AC,DC',
            'max_power_kw'   => 'sometimes|numeric|min:1',
            'status'         => 'sometimes|in:Available,Busy,Maintenance,OutOfService',
        ]);

        $connector->update($request->only(['connector_type', 'power_type', 'max_power_kw', 'status']));

        return $this->successResponse('تم تحديث بيانات المقبس بنجاح.', $connector);
    }

    public function destroyConnector(Request $request, $id)
    {
        $connector = Connector::with('charger')->findOrFail($id);

        if (!$this->canManageStation($request->user(), $connector->charger->station_id ?? null)) {
            return $this->errorResponse('غير مصرح لك بحذف هذا المقبس.', 403);
        }

        $connector->delete();

        return $this->successResponse('تم حذف المقبس بنجاح.');
    }

    // --- 4. إدارة الحجوزات والجلسات (ADM-014 -> ADM-022) ---
    public function reservationsIndex(Request $request)
    {
        $managerStationId = $this->getManagerStationId($request->user());
        $query = Reservation::with(['user:id,full_name,phone,email', 'vehicle', 'station:id,name,city', 'charger:id,code,type'])
            ->orderBy('date', 'desc')
            ->orderBy('start_time', 'desc');

        if ($managerStationId !== null) {
            $query->where('station_id', $managerStationId);
        } elseif ($request->filled('station_id')) {
            $query->where('station_id', $request->station_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('date')) {
            $query->whereDate('date', $request->date);
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 15)));
        return $this->successResponse('تم جلب قائمة الحجوزات بنجاح.', $query->paginate($perPage));
    }

    public function cancelReservationAdmin(Request $request, $id)
    {
        $reservation = Reservation::findOrFail($id);

        if (!$this->canManageStation($request->user(), $reservation->station_id)) {
            return $this->errorResponse('غير مصرح لك بإلغاء حجز في محطة أخرى.', 403);
        }

        if ($reservation->status !== 'Confirmed') {
            return $this->errorResponse('لا يمكن إلغاء هذا الحجز لأنه ليس بحالة Confirmed.', 400);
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
            '❌ تم إلغاء الحجز من قبل الإدارة',
            "تم إلغاء حجزك رقم #{$reservation->id} من قبل الإدارة. السبب: {$reason}.",
            'ReservationCancelled',
            true
        );

        return $this->successResponse('تم إلغاء الحجز وتحرير الشاحن بنجاح.', $reservation);
    }

    public function sessionsIndex(Request $request)
    {
        app(ChargingAutomationService::class)->syncRealTimeSessions();

        $managerStationId = $this->getManagerStationId($request->user());
        $query = ChargingSession::with(['reservation.user:id,full_name,phone', 'reservation.vehicle', 'reservation.station:id,name', 'reservation.charger:id,code,type', 'payment'])
            ->orderBy('id', 'desc');

        if ($managerStationId !== null) {
            $query->whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId));
        } elseif ($request->filled('station_id')) {
            $query->whereHas('reservation', fn ($q) => $q->where('station_id', $request->station_id));
        }

        if ($request->filled('charging_status')) {
            $query->where('charging_status', $request->charging_status);
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 15)));
        return $this->successResponse('تم جلب جلسات الشحن بنجاح.', $query->paginate($perPage));
    }

    // --- 5. إدارة المدفوعات والاسترداد (ADM-024 -> ADM-028, FR-083, FR-090) ---
    public function paymentsIndex(Request $request)
    {
        $managerStationId = $this->getManagerStationId($request->user());
        $query = Payment::with(['user:id,full_name,phone,email', 'session.reservation.station:id,name', 'session.reservation.charger:id,code'])
            ->orderBy('id', 'desc');

        if ($managerStationId !== null) {
            $query->whereHas('session.reservation', fn ($q) => $q->where('station_id', $managerStationId));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('payment_method')) {
            $query->where('payment_method', $request->payment_method);
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 15)));
        return $this->successResponse('تم جلب سجل المدفوعات بنجاح.', $query->paginate($perPage));
    }

    public function refundPayment(Request $request, $id)
    {
        $payment = Payment::with('session.reservation')->findOrFail($id);

        if ($payment->status !== 'Paid') {
            return $this->errorResponse('لا يمكن استرداد عملية دفع غير مدفوعة (Paid).', 400);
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
                    'reference'     => 'استرداد مبلغ فاتورة #' . $payment->id . ' - ' . $request->input('reason', 'قرار إداري'),
                ]);
            }

            $payment->update(['status' => 'Refunded']);
            DB::commit();

            FCMService::sendAndSave(
                $payment->user_id,
                '💸 تم استرداد مبلغ الدفع (Refund)',
                'تم استرداد مبلغ ' . number_format($payment->total_amount) . ' ل.س للفاتورة رقم #' . $payment->id . '.',
                'PaymentSuccessful',
                true
            );

            return $this->successResponse('تم استرداد المبلغ وتحديث حالة الدفع إلى Refunded بنجاح.', $payment);
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->errorResponse('حدث خطأ أثناء تنفيذ الاسترداد: ' . $e->getMessage(), 500);
        }
    }

    // --- 6. التقييمات وتذاكر الدعم والإشعارات المستهدفة (FR-100, FR-107, ADM-030 -> ADM-036) ---
    public function reviewsIndex(Request $request)
    {
        $query = Review::with(['user:id,full_name', 'station:id,name,city'])->latest();
        if ($request->filled('station_id')) {
            $query->where('station_id', $request->station_id);
        }
        $perPage = max(1, min(100, (int) $request->input('per_page', 15)));

        return $this->successResponse('تم جلب قائمة التقييمات بنجاح.', $query->paginate($perPage));
    }

    public function updateTicket(Request $request, $id)
    {
        $request->validate([
            'status'      => 'sometimes|in:Open,In Progress,Resolved,Closed,pending,replied',
            'assigned_to' => 'nullable|exists:users,id',
            'admin_reply' => 'nullable|string|max:2000',
        ]);

        $ticket = Report::findOrFail($id);
        $ticket->update($request->only(['status', 'assigned_to', 'admin_reply']));

        FCMService::sendAndSave(
            $ticket->user_id,
            '🎫 تحديث حالة تذكرة الدعم #' . $ticket->id,
            'تم تحديث حالة تذكرتك إلى: ' . $ticket->status . ($ticket->admin_reply ? " — الرد: {$ticket->admin_reply}" : ''),
            'TicketUpdated',
            true
        );

        return $this->successResponse('تم تحديث تذكرة الدعم بنجاح.', $ticket->load(['user:id,full_name', 'assignee:id,full_name']));
    }

    public function sendTargetedNotification(Request $request)
    {
        $request->validate([
            'user_id'     => 'nullable|exists:users,id',
            'user_ids'    => 'nullable|array',
            'user_ids.*'  => 'exists:users,id',
            'send_to_all' => 'nullable|boolean',
            'title'       => 'required|string|max:255',
            'body'        => 'required|string',
            'type'        => 'nullable|string|max:50',
        ]);

        if ($request->boolean('send_to_all')) {
            $targets = User::where('status', 'active')->pluck('id')->toArray();
        } elseif ($request->filled('user_ids')) {
            $targets = array_unique($request->user_ids);
        } elseif ($request->filled('user_id')) {
            $targets = [(int) $request->user_id];
        } else {
            return $this->errorResponse('يرجى تحديد user_id أو user_ids أو تفعيل send_to_all.', 422);
        }

        $type = $request->input('type', 'AdminAlert');
        foreach ($targets as $uid) {
            FCMService::sendAndSave((int) $uid, $request->title, $request->body, $type, true);
        }

        return $this->successResponse('تم إرسال الإشعار بنجاح.', [
            'recipients_count' => count($targets),
        ]);
    }
}
