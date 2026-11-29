<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Charger;
use App\Models\ChargingSession;
use App\Models\Connector;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Report;
use App\Models\Reservation;
use App\Models\Review;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\ChargingAutomationService;
use App\Services\FCMService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;

class PortalApiController extends Controller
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

    private function getPricingSettings(): object
    {
        return app(ChargingAutomationService::class)->getPricingSettings();
    }

    private function isSuperAdmin(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return ((int) $user->getRawOriginal('is_admin') === 2)
            || in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com'])
            || (method_exists($user, 'hasRole') && $user->hasRole('super-admin'));
    }

    private function hasAdminPermission(?User $user, string $permission): bool
    {
        if (!$user) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return method_exists($user, 'can') && $user->can($permission);
    }

    private function isManagerOrAdmin(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return ((int) $user->getRawOriginal('is_admin') >= 1)
            || in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com'])
            || (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super-admin', 'station-manager']))
            || (method_exists($user, 'getAllPermissions') && $user->getAllPermissions()->isNotEmpty() && !$user->hasRole('ev-user'));
    }

    private function canAccessSupportTickets(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $this->isSuperAdmin($user)
            || $this->hasAdminPermission($user, 'tickets.view')
            || (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super-admin', 'support-staff']));
    }

    private function getManagerStationId(?User $user): ?int
    {
        if ($this->isSuperAdmin($user)) {
            return null;
        }

        if ($user && ((int) $user->getRawOriginal('is_admin') === 1 || (method_exists($user, 'hasRole') && $user->hasRole('station-manager')))) {
            return $user->station_id ? (int) $user->station_id : -1;
        }

        return null;
    }

    private function canManageStation(?User $user, ?int $stationId): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        $managerStationId = $this->getManagerStationId($user);
        if ($managerStationId === null) {
            return true;
        }

        return $managerStationId > 0 && (int) $stationId === $managerStationId;
    }

    private function getConsecutiveNoShowCount($userId): int
    {
        $reservations = Reservation::where('user_id', $userId)
            ->whereIn('status', ['Completed', 'NoShow', 'Cancelled'])
            ->orderBy('id', 'desc')
            ->get();

        $count = 0;
        foreach ($reservations as $res) {
            if ($res->status === 'Completed' || in_array($res->cancellation_reason, ['ClearedBySession', 'ResetByAdmin'])) {
                break;
            }
            if (
                $res->status === 'NoShow' ||
                in_array($res->cancellation_reason, ['LateCancellation', 'LateArrival'])
            ) {
                $count++;
            }
        }

        return $count;
    }

    private function releaseChargerIfNoOtherBookings(int $chargerId): void
    {
        app(ChargingAutomationService::class)->releaseChargerIfNoOtherBookings($chargerId);
    }

    private function syncRealTimeSessions(): void
    {
        app(ChargingAutomationService::class)->syncRealTimeSessions();
    }

    // =========================================================================
    // 1. الملف الشخصي، التحقق من OTP، واستعادة كلمة المرور (Profile & Auth OTP)
    // =========================================================================

    public function resendOtp(Request $request)
    {
        $request->validate([
            'phone' => 'required_without:email|nullable|string',
            'email' => 'required_without:phone|nullable|email',
        ]);

        $identifier = $request->phone ?? strtolower(trim((string) $request->email));
        $user = User::where('phone', $identifier)->orWhere('email', $identifier)->first();

        if (!$user) {
            return $this->errorResponse('المستخدم غير موجود.', 404);
        }

        $otpCode = (string) random_int(100000, 999999);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $identifier],
            ['token' => $otpCode, 'created_at' => now()]
        );

        FCMService::sendAndSave(
            $user->id,
            '🔐 رمز التحقق لتأكيد الحساب (OTP)',
            "رمز التحقق الخاص بك هو: <b>{$otpCode}</b> (صالح لمدة 15 دقيقة).",
            'SecurityAlert',
            true
        );

        return $this->successResponse('تم إرسال رمز التحقق بنجاح.', [
            'identifier' => $identifier,
        ]);
    }

    public function verifyOtp(Request $request)
    {
        $request->validate([
            'phone'    => 'required_without:email|nullable|string',
            'email'    => 'required_without:phone|nullable|email',
            'otp_code' => 'required|string|size:6',
        ]);

        $identifier = $request->phone ?? strtolower(trim((string) $request->email));

        $record = DB::table('password_reset_tokens')
            ->where('email', $identifier)
            ->where('token', $request->otp_code)
            ->first();

        if (!$record || Carbon::parse($record->created_at)->addMinutes(15)->isPast()) {
            return $this->errorResponse('رمز التحقق غير صحيح أو منتهي الصلاحية.', 422);
        }

        $user = User::where('phone', $identifier)->orWhere('email', $identifier)->firstOrFail();
        $user->update([
            'phone_verified_at' => $request->filled('phone') ? now() : $user->phone_verified_at,
            'email_verified_at' => $request->filled('email') ? now() : $user->email_verified_at,
        ]);

        DB::table('password_reset_tokens')->where('email', $identifier)->delete();

        return $this->successResponse('تم التحقق وتفعيل الحساب بنجاح.', $user);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'full_name' => 'required|string|max:255',
            'phone'     => 'nullable|string|max:30|unique:users,phone,' . $user->id,
            'email'     => 'required|email|max:255|unique:users,email,' . $user->id,
            'password'  => 'nullable|string|min:6',
        ]);

        $data = [
            'full_name' => $request->full_name,
            'phone'     => $request->phone,
            'email'     => strtolower(trim($request->email)),
        ];

        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $user->update($data);

        return $this->successResponse('تم تحديث الملف الشخصي بنجاح.', $user);
    }

    public function deleteAccount(Request $request)
    {
        $user = $request->user();

        $hasActive = ChargingSession::whereHas('reservation', fn ($q) => $q->where('user_id', $user->id))
            ->where('charging_status', 'InProgress')
            ->exists();

        if ($hasActive) {
            return $this->errorResponse('لا يمكن حذف الحساب أثناء وجود جلسة شحن جارية.', 400);
        }

        $confirmedChargerIds = Reservation::where('user_id', $user->id)
            ->where('status', 'Confirmed')
            ->pluck('charger_id')
            ->unique();

        Reservation::where('user_id', $user->id)
            ->where('status', 'Confirmed')
            ->update(['status' => 'Cancelled', 'cancelled_by' => 'User', 'cancelled_at' => now()]);

        foreach ($confirmedChargerIds as $chargerId) {
            $this->releaseChargerIfNoOtherBookings((int) $chargerId);
        }

        $user->update(['status' => 'deleted']);

        if (method_exists($user, 'token') && $user->token()) {
            $user->token()->revoke();
        }

        return $this->successResponse('تم إغلاق وحذف الحساب بنجاح.');
    }

    public function sendResetOtp(Request $request)
    {
        $request->validate(['email' => 'required|email|exists:users,email']);
        $email = strtolower(trim($request->email));
        $otpCode = (string) random_int(100000, 999999);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            ['token' => $otpCode, 'created_at' => now()]
        );

        $user = User::where('email', $email)->first();
        FCMService::sendAndSave(
            $user->id,
            '🔐 رمز استعادة كلمة المرور',
            "رمز التحقق الخاص بك لإعادة تعيين كلمة المرور هو: <b>{$otpCode}</b> (صالح لمدة 15 دقيقة).",
            'PasswordReset',
            true
        );

        return $this->successResponse('تم إرسال رمز التحقق المكون من 6 أرقام إلى بريدك الإلكتروني.', ['email' => $email]);
    }

    public function resetPasswordWithOtp(Request $request)
    {
        $request->validate([
            'email'    => 'required|email|exists:users,email',
            'otp_code' => 'required|string|size:6',
            'password' => 'required|string|min:6|confirmed',
        ]);

        $email = strtolower(trim($request->email));

        $record = DB::table('password_reset_tokens')
            ->where('email', $email)
            ->where('token', $request->otp_code)
            ->first();

        if (!$record || Carbon::parse($record->created_at)->addMinutes(15)->isPast()) {
            return $this->errorResponse('رمز التحقق غير صحيح أو منتهي الصلاحية.', 422);
        }

        $user = User::where('email', $email)->first();
        $user->update(['password' => Hash::make($request->password)]);
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        return $this->successResponse('تم تغيير كلمة المرور بنجاح.');
    }

    // =========================================================================
    // 2. المحطات والشواحن والإحداثيات والبحث (Stations, Chargers & Coordinates)
    // =========================================================================

    public function stations(Request $request)
    {
        $query = Station::with(['chargers.connectors'])->where('status', 'Active');

        if ($request->filled('city')) {
            $query->where('city', $request->city);
        }
        if ($request->filled('search_q')) {
            $q = $request->search_q;
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")->orWhere('address', 'like', "%{$q}%");
            });
        }

        $stations = $query->get()->map(function ($st) {
            $avg = Review::where('station_id', $st->id)->avg('rating');
            $st->avg_rating = $avg ? round($avg, 1) : 0;
            $st->available_chargers_count = $st->chargers->where('status', 'Available')->count();
            $st->latitude = $st->latitude ? (float) $st->latitude : null;
            $st->longitude = $st->longitude ? (float) $st->longitude : null;
            return $st;
        });

        if ($request->filled('type')) {
            $stations = $stations->filter(fn ($st) => $st->chargers->contains('type', $request->type))->values();
        }
        if ($request->boolean('only_available')) {
            $stations = $stations->filter(fn ($st) => $st->available_chargers_count > 0)->values();
        }

        return $this->successResponse('تم جلب قائمة المحطات مع إحداثياتها بنجاح.', $stations);
    }

    public function stationDetails($id)
    {
        $station = Station::with(['chargers.connectors'])->find($id);
        if (!$station) {
            return $this->errorResponse('المحطة غير موجودة.', 404);
        }
        $avg = Review::where('station_id', $station->id)->avg('rating');
        $station->avg_rating = $avg ? round($avg, 1) : 0;
        $station->latitude = $station->latitude ? (float) $station->latitude : null;
        $station->longitude = $station->longitude ? (float) $station->longitude : null;

        return $this->successResponse('تم جلب تفاصيل المحطة وإحداثياتها بنجاح.', $station);
    }

    public function stationChargers($stationId)
    {
        $chargers = Charger::with('connectors')->where('station_id', $stationId)->get();
        return $this->successResponse('تم جلب شواحن المحطة بنجاح.', $chargers);
    }

    public function storeStation(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'stations.create')) {
            return $this->errorResponse('غير مصرح لك بإضافة محطات.', 403);
        }

        $request->validate([
            'name'          => 'required|string|max:255',
            'city'          => 'required|string|max:100',
            'address'       => 'required|string|max:255',
            'latitude'      => 'nullable|numeric|between:-90,90',
            'longitude'     => 'nullable|numeric|between:-180,180',
            'description'   => 'nullable|string',
            'working_hours' => 'nullable|string|max:100',
            'facilities'    => 'nullable|string|max:1000',
            'contact_info'  => 'nullable|string|max:255',
            'status'        => 'required|in:Active,Maintenance,Inactive',
        ]);

        $station = Station::create([
            'name'          => $request->name,
            'city'          => $request->city,
            'address'       => $request->address,
            'latitude'      => $request->latitude ?? 33.5138,
            'longitude'     => $request->longitude ?? 36.2765,
            'description'   => $request->description,
            'working_hours' => $request->working_hours ?? '24/7',
            'facilities'    => $request->facilities,
            'contact_info'  => $request->contact_info,
            'status'        => $request->status,
        ]);

        return $this->successResponse('تمت إضافة المحطة بنجاح.', $station, 201);
    }

    public function updateStation(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'stations.update')) {
            return $this->errorResponse('غير مصرح لك بتعديل المحطات.', 403);
        }

        $station = Station::findOrFail($id);

        $request->validate([
            'name'          => 'sometimes|string|max:255',
            'city'          => 'sometimes|string|max:100',
            'address'       => 'sometimes|string|max:255',
            'latitude'      => 'nullable|numeric|between:-90,90',
            'longitude'     => 'nullable|numeric|between:-180,180',
            'description'   => 'nullable|string',
            'working_hours' => 'nullable|string|max:100',
            'facilities'    => 'nullable|string|max:1000',
            'contact_info'  => 'nullable|string|max:255',
            'status'        => 'sometimes|in:Active,Maintenance,Inactive',
        ]);

        $station->update($request->only([
            'name', 'city', 'address', 'latitude', 'longitude',
            'description', 'working_hours', 'facilities', 'contact_info', 'status',
        ]));

        return $this->successResponse('تم تحديث بيانات المحطة بنجاح.', $station);
    }

    public function destroyStation(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'stations.delete')) {
            return $this->errorResponse('غير مصرح لك بحذف المحطات.', 403);
        }

        $station = Station::findOrFail($id);
        $station->delete();

        return $this->successResponse('تم حذف المحطة بنجاح.');
    }

    // =========================================================================
    // 3. إدارة المركبات الكهربائية (Vehicles CRUD + Default)
    // =========================================================================

    public function vehicles(Request $request)
    {
        $vehicles = Vehicle::where('user_id', $request->user()->id)->get();
        return $this->successResponse('تم جلب مركبات المستخدم بنجاح.', $vehicles);
    }

    public function storeVehicle(Request $request)
    {
        $request->validate([
            'manufacturer'     => 'required|string|max:255',
            'model'            => 'required|string|max:255',
            'year'             => 'nullable|integer',
            'battery_capacity' => 'required|numeric|min:1',
            'ac_max'           => 'nullable|numeric|min:0',
            'dc_max'           => 'nullable|numeric|min:0',
            'connectors'       => 'required|string',
        ]);

        $hasVehicles = Vehicle::where('user_id', $request->user()->id)->exists();

        $vehicle = Vehicle::create([
            'user_id'          => $request->user()->id,
            'manufacturer'     => $request->manufacturer,
            'model'            => $request->model,
            'year'             => $request->year ?? 2025,
            'battery_capacity' => $request->battery_capacity,
            'ac_max'           => $request->ac_max ?? 11,
            'dc_max'           => $request->dc_max ?? 100,
            'connectors'       => $request->connectors,
            'is_default'       => !$hasVehicles,
        ]);

        return $this->successResponse('تمت إضافة المركبة بنجاح.', $vehicle, 201);
    }

    public function updateVehicle(Request $request, $id)
    {
        $vehicle = Vehicle::where('user_id', $request->user()->id)->findOrFail($id);

        $request->validate([
            'manufacturer'     => 'required|string|max:255',
            'model'            => 'required|string|max:255',
            'year'             => 'nullable|integer',
            'battery_capacity' => 'required|numeric|min:1',
            'ac_max'           => 'nullable|numeric|min:0',
            'dc_max'           => 'nullable|numeric|min:0',
            'connectors'       => 'required|string',
        ]);

        $vehicle->update($request->only([
            'manufacturer', 'model', 'year', 'battery_capacity', 'ac_max', 'dc_max', 'connectors'
        ]));

        return $this->successResponse('تم تحديث بيانات المركبة بنجاح.', $vehicle);
    }

    public function setDefaultVehicle(Request $request, $id)
    {
        Vehicle::where('user_id', $request->user()->id)->update(['is_default' => false]);
        Vehicle::where('user_id', $request->user()->id)->where('id', $id)->update(['is_default' => true]);

        $vehicle = Vehicle::where('user_id', $request->user()->id)->findOrFail($id);
        return $this->successResponse('تم تعيين المركبة كمركبة افتراضية.', $vehicle);
    }

    public function destroyVehicle(Request $request, $id)
    {
        $vehicle = Vehicle::where('user_id', $request->user()->id)->findOrFail($id);
        $vehicle->delete();

        return $this->successResponse('تم حذف المركبة بنجاح.');
    }

    // =========================================================================
    // 4. الحجوزات الذكية المعتمدة على الطاقة (Energy-Based Reservations)
    // =========================================================================

    public function compatibleChargers(Request $request)
    {
        $request->validate([
            'vehicle_id' => 'required|exists:vehicles,id',
            'station_id' => 'required|exists:stations,id',
            'date'       => 'nullable|date',
            'start_time' => 'nullable',
        ]);

        $station = Station::findOrFail($request->station_id);
        if ($station->status !== 'Active') {
            return $this->errorResponse('المحطة مغلقة أو تحت الصيانة حالياً.', 400);
        }

        $vehicle = Vehicle::where('user_id', $request->user()->id)->findOrFail($request->vehicle_id);
        $supportedConnectors = array_map('trim', explode(',', $vehicle->connectors));

        $compatible = Charger::with('connectors')
            ->where('station_id', $request->station_id)
            ->whereNotIn('status', ['Maintenance', 'OutOfService', 'Out of Service'])
            ->get()
            ->filter(function ($charger) use ($vehicle, $supportedConnectors, $request) {
                $maxP = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
                if (!$maxP || $maxP <= 0) {
                    return false;
                }

                $hasConn = Connector::where('charger_id', $charger->id)
                    ->whereIn('connector_type', $supportedConnectors)
                    ->where('status', 'Available')
                    ->exists();

                if (!$hasConn) {
                    return false;
                }

                if ($request->filled(['date', 'start_time'])) {
                    $checkTime = Carbon::parse($request->start_time)->format('H:i:s');
                    $targetDateTime = Carbon::parse($request->date . ' ' . $request->start_time);

                    if (in_array($charger->status, ['Busy', 'Charging Completed']) && $targetDateTime->isToday() && $targetDateTime->lte(Carbon::now()->addMinutes(30))) {
                        return false;
                    }

                    $hasConflict = Reservation::where('charger_id', $charger->id)
                        ->where('date', $request->date)
                        ->where('status', 'Confirmed')
                        ->where('start_time', '<=', $checkTime)
                        ->where('estimated_end_time', '>', $checkTime)
                        ->exists();

                    if ($hasConflict) {
                        return false;
                    }
                } elseif (in_array($charger->status, ['Busy', 'Charging Completed'])) {
                    return false;
                }

                return true;
            })->values();

        return $this->successResponse('تم جلب الشواحن المتوافقة مع المركبة.', [
            'auto_selected_charger' => $compatible->first(),
            'compatible_chargers'   => $compatible,
        ]);
    }

    public function calculateEstimation(Request $request)
    {
        $request->validate([
            'vehicle_id'  => 'required|exists:vehicles,id',
            'charger_id'  => 'required|exists:chargers,id',
            'current_soc' => 'required|numeric|min:0|max:99',
            'target_soc'  => 'required|numeric|min:1|max:100|gt:current_soc',
        ]);

        $vehicle = Vehicle::findOrFail($request->vehicle_id);
        $charger = Charger::findOrFail($request->charger_id);
        $pricing = $this->getPricingSettings();

        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        if (!$vehicleMaxPower || $vehicleMaxPower <= 0) {
            return $this->errorResponse('السيارة لا تدعم هذا النوع من الشحن.', 400);
        }

        
        $actualPower = round((float) min((float) $charger->max_power_kw, (float) $vehicleMaxPower), 2);
        $socDiff = $request->target_soc - $request->current_soc;
        $requiredEnergy = round(($vehicle->battery_capacity * $socDiff) / 100, 2);
        $estimatedMinutes = (int) ceil(($requiredEnergy / max($actualPower, 1)) * 60);
        $pricePerKwh = $charger->type === 'AC' ? $pricing->ac_price_syp : $pricing->dc_price_syp;
        $estimatedCostSyp = round($requiredEnergy * $pricePerKwh, 0);

        return $this->successResponse('تم حساب تقديرات الطاقة والوقت والتكلفة.', [
            'actual_power_kw'        => $actualPower,
            'energy_required_kwh'    => $requiredEnergy,
            'estimated_duration_min' => $estimatedMinutes,
            'estimated_cost_syp'     => $estimatedCostSyp,
        ]);
    }

    public function reservations(Request $request)
    {
        $reservations = Reservation::with(['station', 'charger', 'vehicle'])
            ->where('user_id', $request->user()->id)
            ->orderBy('date', 'desc')
            ->orderBy('start_time', 'desc')
            ->get();

        return $this->successResponse('تم جلب سجل الحجوزات بنجاح.', $reservations);
    }

    public function showReservation(Request $request, $id)
    {
        $this->syncRealTimeSessions();
        $reservation = Reservation::with(['station', 'charger', 'vehicle', 'session'])
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        return $this->successResponse('تم جلب تفاصيل الحجز.', $reservation);
    }

    public function storeReservation(Request $request)
    {
        $user = $request->user();

        if ($this->getConsecutiveNoShowCount($user->id) >= 3) {
            return $this->errorResponse('تم إيقاف الحجز لحسابك لتجاوزك 3 حالات غياب أو إلغاء متأخر متتالية. يرجى التواصل مع مدير المحطة لإعادة التفعيل.', 403);
        }

        $request->validate([
            'vehicle_id'  => 'required|exists:vehicles,id',
            'charger_id'  => 'required|exists:chargers,id',
            'current_soc' => 'required|numeric|min:0|max:99',
            'target_soc'  => 'required|numeric|min:1|max:100|gt:current_soc',
            'date'        => 'required|date',
            'start_time'  => 'required',
        ]);

        $vehicle = Vehicle::where('user_id', $user->id)->findOrFail($request->vehicle_id);
        $charger = Charger::with('station')->findOrFail($request->charger_id);

        if ($charger->station && $charger->station->status !== 'Active') {
            return $this->errorResponse('المحطة مغلقة أو تحت الصيانة حالياً.', 400);
        }

        if (in_array($charger->status, ['Maintenance', 'OutOfService', 'Out of Service'])) {
            return $this->errorResponse('الشاحن المختار خارج الخدمة أو تحت الصيانة حالياً.', 400);
        }

        $supportedConnectors = array_map('trim', explode(',', $vehicle->connectors));
        $connector = Connector::where('charger_id', $charger->id)
            ->whereIn('connector_type', $supportedConnectors)
            ->first();

        if (!$connector) {
            return $this->errorResponse('مقبس هذا الشاحن غير مدعوم من سيارتك.', 400);
        }

        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        if (!$vehicleMaxPower || $vehicleMaxPower <= 0) {
            return $this->errorResponse('سيارتك لا تدعم قدرة هذا الشاحن.', 400);
        }

        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);
        $socDifference = $request->target_soc - $request->current_soc;
        $requiredEnergy = ($vehicle->battery_capacity * $socDifference) / 100;
        $estimatedDurationMin = (int) ceil(($requiredEnergy / $actualPower) * 60);

        $startTime = Carbon::parse($request->date . ' ' . $request->start_time);
        $arrivalDeadline = $startTime->copy()->addMinutes(10);
        $estimatedEndTime = $startTime->copy()->addMinutes($estimatedDurationMin);

        if (in_array($charger->status, ['Busy', 'Charging Completed']) && $startTime->isToday() && $startTime->lte(Carbon::now()->addMinutes(30))) {
            return $this->errorResponse('الشاحن مشغول حالياً بجلسة شحن نشطة.', 400);
        }

        $startStr = $startTime->format('H:i:s');
        $endStr   = $estimatedEndTime->format('H:i:s');

        $overlappingCharger = Reservation::where('charger_id', $charger->id)
            ->where('date', $request->date)
            ->where('status', 'Confirmed')
            ->where('start_time', '<', $endStr)
            ->where('estimated_end_time', '>', $startStr)
            ->exists();

        if ($overlappingCharger) {
            return $this->errorResponse('يوجد حجز متداخل على نفس الشاحن في هذا الوقت.', 422);
        }

        $overlappingUser = Reservation::where('user_id', $user->id)
            ->where('date', $request->date)
            ->where('status', 'Confirmed')
            ->where('start_time', '<', $endStr)
            ->where('estimated_end_time', '>', $startStr)
            ->exists();

        if ($overlappingUser) {
            return $this->errorResponse('لديك حجز آخر مؤكد ومتداخل في نفس الفترة الزمنية (BR-002).', 422);
        }

        $reservation = Reservation::create([
            'user_id'                => $user->id,
            'vehicle_id'             => $vehicle->id,
            'station_id'             => $charger->station_id,
            'charger_id'             => $charger->id,
            'connector_id'           => $connector->id,
            'date'                   => $request->date,
            'start_time'             => $startStr,
            'arrival_deadline'       => $arrivalDeadline->format('H:i:s'),
            'current_soc_at_booking' => $request->current_soc,
            'target_soc'             => $request->target_soc,
            'energy_required_kwh'    => round($requiredEnergy, 2),
            'estimated_duration_min' => $estimatedDurationMin,
            'estimated_end_time'     => $endStr,
            'status'                 => 'Confirmed',
        ]);

        if ($charger->status === 'Available') {
            $charger->update(['status' => 'Reserved']);
        }

        FCMService::sendAndSave(
            $user->id,
            '📅 تأكيد حجز الشحن',
            "تم تأكيد حجزك في محطة ({$charger->station->name}) على الشاحن ({$charger->code}) بتاريخ {$request->date} الساعة {$startTime->format('H:i')}.",
            'ReservationConfirmed',
            true
        );

        return $this->successResponse('تم تأكيد الحجز بنجاح.', $reservation, 201);
    }

    public function cancelReservation(Request $request, $id)
    {
        $user = $request->user();
        $reservation = Reservation::where('user_id', $user->id)->findOrFail($id);

        if ($reservation->status !== 'Confirmed') {
            return $this->errorResponse('لا يمكن إلغاء هذا الحجز.', 400);
        }

        $reservationDateTime = Carbon::parse($reservation->date . ' ' . $reservation->start_time);
        $diffInMinutes = Carbon::now()->diffInMinutes($reservationDateTime, false);

        if ($diffInMinutes < 0) {
            return $this->errorResponse('لا يمكن إلغاء الحجز لأن موعده قد بدأ أو انقضى.', 400);
        }

        $reason = ($diffInMinutes < 60) ? 'LateCancellation' : null;
        if ($reason === 'LateCancellation') {
            $user->increment('no_show_count');
        }

        $reservation->update([
            'status'              => 'Cancelled',
            'cancelled_by'        => 'User',
            'cancellation_reason' => $reason,
            'cancelled_at'        => Carbon::now(),
        ]);

        $this->releaseChargerIfNoOtherBookings((int) $reservation->charger_id);

        FCMService::sendAndSave(
            $user->id,
            'إلغاء الحجز',
            'تم إلغاء حجزك بنجاح.',
            'ReservationCancelled',
            true
        );

        return $this->successResponse('تم إلغاء الحجز بنجاح.', [
            'reservation'       => $reservation,
            'cancellation_type' => $reason ?? 'Normal',
            'no_show_count'     => $this->getConsecutiveNoShowCount($user->id),
        ]);
    }

    // =========================================================================
    // 5. جلسات الشحن (حساب تلقائي مع الزمن الفعلي) والدفع والمحفظة
    // =========================================================================

    public function activeSession(Request $request)
    {
        $this->syncRealTimeSessions();

        $user = $request->user();
        $paidSessionIds = Payment::where('user_id', $user->id)->where('status', 'Paid')->pluck('session_id')->toArray();

        $activeSession = ChargingSession::with(['reservation.station', 'reservation.charger', 'reservation.vehicle'])
            ->whereHas('reservation', fn ($q) => $q->where('user_id', $user->id))
            ->where(function ($q) use ($paidSessionIds) {
                $q->where('charging_status', 'InProgress')->orWhereNotIn('id', $paidSessionIds);
            })
            ->latest()
            ->first();

        if ($activeSession && $activeSession->charging_status === 'InProgress') {
            $elapsedSec = max(0, Carbon::parse($activeSession->actual_start_time)->diffInSeconds(Carbon::now(), false));
            $activeSession->elapsed_seconds = $elapsedSec;
            $activeSession->elapsed_minutes = round($elapsedSec / 60, 2);
        }

        return $this->successResponse('تم جلب الجلسة النشطة محدثة حسب الزمن الفعلي بنجاح.', $activeSession);
    }

    public function chargingHistory(Request $request)
    {
        $this->syncRealTimeSessions();

        $query = ChargingSession::with(['reservation.station', 'reservation.charger', 'reservation.vehicle', 'payment'])
            ->whereHas('reservation', fn ($q) => $q->where('user_id', $request->user()->id))
            ->orderBy('id', 'desc');

        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }

        return $this->successResponse('تم جلب سجل الشحن بنجاح.', $query->get());
    }

    public function simulateSession($sessionId)
    {
        $this->syncRealTimeSessions();

        $session = ChargingSession::with(['reservation.vehicle', 'reservation.charger'])->findOrFail($sessionId);

        if ($session->charging_status !== 'InProgress') {
            return $this->errorResponse('الجلسة ليست قيد الشحن حالياً.', 400);
        }

        $elapsedSec = max(0, Carbon::parse($session->actual_start_time)->diffInSeconds(Carbon::now(), false));
        $session->elapsed_seconds = $elapsedSec;
        $session->elapsed_minutes = round($elapsedSec / 60, 2);

        return $this->successResponse('تم تحديث القراءة رياضياً حسب الزمن الفعلي المنقضي.', $session);
    }

    public function userStopSession(Request $request, $sessionId)
    {
        $this->syncRealTimeSessions();

        $session = ChargingSession::with(['reservation.charger', 'reservation'])->findOrFail($sessionId);

        if ($session->reservation->user_id !== $request->user()->id) {
            return $this->errorResponse('غير مصرح لك بإيقاف هذه الجلسة.', 403);
        }
        if ($session->charging_status !== 'InProgress') {
            return $this->errorResponse('الجلسة منتهية بالفعل.', 400);
        }

        $now = Carbon::now();
        $charger = $session->reservation->charger;
        $pricing = $this->getPricingSettings();

        $pricePerKwhSyp = $session->price_per_kwh !== null
            ? (float) $session->price_per_kwh
            : (float) ($charger->type === 'AC' ? $pricing->ac_price_syp : $pricing->dc_price_syp);

        $energyCostSyp = round($session->energy_delivered_kwh * $pricePerKwhSyp, 0);
        $graceEnd = $now->copy()->addMinutes(10);

        $session->update([
            'charging_status'       => 'Completed',
            'actual_end_time'       => $now,
            'session_end_reason'    => 'UserStop',
            'grace_period_end_time' => $graceEnd,
            'final_cost'            => $energyCostSyp,
        ]);

        $session->reservation->update(['status' => 'Completed']);
        $charger->update(['status' => 'Charging Completed']);

        FCMService::sendAndSave(
            $request->user()->id,
            '🛑 تم إيقاف الشحن بناءً على طلبك (User Stop)',
            "تم إيقاف شحن مركبتك عند نسبة ({$session->current_soc}%) وتكلفة طاقة (" . number_format($energyCostSyp) . " ل.س). بدأت مهلة السماح المجانية (10 دقائق).",
            'ChargingCompleted',
            true
        );

        return $this->successResponse('تم إيقاف الشحن بناءً على طلبك (User Stop) وبدأت مهلة السماح (10 دقائق).', $session);
    }

    public function processPayment(Request $request)
    {
        $request->validate([
            'session_id'     => 'required|exists:charging_sessions,id',
            'payment_method' => 'required|in:Wallet,Cash,Stripe',
        ]);

        $session = ChargingSession::with(['reservation.charger', 'reservation.station'])->findOrFail($request->session_id);

        if ($session->charging_status !== 'Completed' || is_null($session->vacated_at)) {
            return $this->errorResponse('لا يمكن الدفع قبل إيقاف الشحن وتأكيد مغادرة المركبة من قبل مدير المحطة.', 400);
        }

        $netEnergyCost = max(0, $session->final_cost - $session->overstay_fee_accrued);

        $payment = Payment::firstOrCreate(
            ['session_id' => $session->id],
            [
                'user_id'      => $session->reservation->user_id,
                'energy_cost'  => round($netEnergyCost, 0),
                'overstay_fee' => round($session->overstay_fee_accrued, 0),
                'total_amount' => round($session->final_cost, 0),
                'status'       => 'Pending',
            ]
        );

        if ($payment->status === 'Paid') {
            return $this->errorResponse('تم سداد هذه الجلسة مسبقاً.', 400);
        }

        $payerId = $session->reservation->user_id;

        DB::beginTransaction();
        try {
            if ($request->payment_method === 'Wallet') {
                $wallet = Wallet::firstOrCreate(['user_id' => $payerId], ['balance' => 0]);

                if ($wallet->balance < $payment->total_amount) {
                    DB::rollBack();
                    FCMService::sendAndSave(
                        $payerId,
                        '❌ تعذر إتمام الدفع عبر المحفظة',
                        'رصيد المحفظة غير كافٍ لإتمام الدفع. يرجى شحن المحفظة أو اختيار طريقة دفع أخرى.',
                        'PaymentFailed',
                        false
                    );
                    return $this->errorResponse('رصيد المحفظة غير كافٍ (' . number_format($wallet->balance) . ' ل.س). اختر طريقة دفع أخرى.', 400);
                }

                $wallet->balance -= $payment->total_amount;
                $wallet->save();

                WalletTransaction::create([
                    'wallet_id'     => $wallet->id,
                    'type'          => 'Charging Payment',
                    'amount'        => $payment->total_amount,
                    'balance_after' => $wallet->balance,
                    'reference'     => 'سداد فاتورة جلسة شحن #' . $session->id,
                ]);
            }

            $payment->update([
                'payment_method' => $request->payment_method,
                'status'         => 'Paid',
                'paid_at'        => now(),
            ]);

            if ($session->reservation && $session->reservation->charger_id) {
                $this->releaseChargerIfNoOtherBookings((int) $session->reservation->charger_id);
            }

            DB::commit();

            FCMService::sendAndSave(
                $payerId,
                '✅ تم الدفع بنجاح وتحرير الشاحن',
                "تم سداد مبلغ " . number_format($payment->total_amount) . " ل.س للجلسة رقم #{$session->id} بنجاح.",
                'PaymentSuccessful',
                true
            );

            return $this->successResponse('تم سداد الفاتورة وتحرير الشاحن بنجاح.', $payment);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->errorResponse('خطأ أثناء معالجة الدفع: ' . $e->getMessage(), 500);
        }
    }

    public function myPayments(Request $request)
    {
        $payments = Payment::with('session.reservation.station')->where('user_id', $request->user()->id)->latest()->get();
        return $this->successResponse('تم جلب سجل المدفوعات بنجاح.', $payments);
    }

    public function walletInfo(Request $request)
    {
        $wallet = Wallet::firstOrCreate(['user_id' => $request->user()->id], ['balance' => 0]);
        $transactions = WalletTransaction::where('wallet_id', $wallet->id)->latest()->get();

        return $this->successResponse('تم جلب بيانات المحفظة بنجاح.', [
            'wallet'       => $wallet,
            'transactions' => $transactions,
        ]);
    }

    public function depositWallet(Request $request)
    {
        $request->validate(['amount' => 'required|numeric|min:1000']);
        $wallet = Wallet::firstOrCreate(['user_id' => $request->user()->id], ['balance' => 0]);
        $wallet->balance += $request->amount;
        $wallet->save();

        $tx = WalletTransaction::create([
            'wallet_id'     => $wallet->id,
            'type'          => 'Deposit',
            'amount'        => $request->amount,
            'balance_after' => $wallet->balance,
            'reference'     => 'شحن رصيد عبر التطبيق',
        ]);

        return $this->successResponse('تم شحن المحفظة بنجاح.', ['wallet' => $wallet, 'transaction' => $tx]);
    }

    // =========================================================================
    // 6. المفضلة، التقييمات (BR-012)، الشكاوى، والإشعارات
    // =========================================================================

    public function favorites(Request $request)
    {
        $favIds = DB::table('favorites')->where('user_id', $request->user()->id)->pluck('station_id');
        $stations = Station::with('chargers')->whereIn('id', $favIds)->get();
        return $this->successResponse('تم جلب المحطات المفضلة بنجاح.', $stations);
    }

    public function toggleFavorite(Request $request, $stationId)
    {
        $userId = $request->user()->id;
        $exists = DB::table('favorites')->where('user_id', $userId)->where('station_id', $stationId)->exists();

        if ($exists) {
            DB::table('favorites')->where('user_id', $userId)->where('station_id', $stationId)->delete();
            return $this->successResponse('تمت إزالة المحطة من المفضلة.', ['is_favorite' => false]);
        }

        DB::table('favorites')->insert([
            'user_id'    => $userId,
            'station_id' => $stationId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->successResponse('تمت إضافة المحطة إلى المفضلة.', ['is_favorite' => true]);
    }

    public function stationReviews($stationId)
    {
        $reviews = Review::with('user:id,full_name')->where('station_id', $stationId)->latest()->get();
        return $this->successResponse('تم جلب تقييمات المحطة.', $reviews);
    }

    public function storeReview(Request $request)
    {
        $request->validate([
            'station_id' => 'required|exists:stations,id',
            'rating'     => 'required|integer|min:1|max:5',
            'comment'    => 'nullable|string|max:500',
        ]);

        $hasVisited = DB::table('reservations')
            ->leftJoin('charging_sessions', 'reservations.id', '=', 'charging_sessions.reservation_id')
            ->where('reservations.user_id', $request->user()->id)
            ->where('reservations.station_id', $request->station_id)
            ->where(function ($q) {
                $q->where('reservations.status', 'Completed')
                  ->orWhere('charging_sessions.charging_status', 'Completed');
            })
            ->exists();

        if (!$hasVisited) {
            return $this->errorResponse('عذراً، لا يمكنك تقييم هذه المحطة قبل إتمام جلسة شحن مكتملة فيها (BR-012).', 403);
        }

        $review = Review::updateOrCreate(
            ['user_id' => $request->user()->id, 'station_id' => $request->station_id],
            ['rating' => $request->rating, 'comment' => $request->comment]
        );

        return $this->successResponse('تم حفظ التقييم بنجاح.', $review, 201);
    }

    public function myTickets(Request $request)
    {
        $tickets = Report::with(['station:id,name', 'assignee:id,full_name'])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get();

        return $this->successResponse('تم جلب تذاكر الدعم الخاصة بك.', $tickets);
    }

    public function storeTicket(Request $request)
    {
        $request->validate([
            'category'   => 'nullable|string|max:100',
            'subject'    => 'nullable|string|max:255',
            'message'    => 'required|string|max:1000',
            'station_id' => 'nullable|exists:stations,id',
            'session_id' => 'nullable|exists:charging_sessions,id',
        ]);

        $ticket = Report::create([
            'user_id'    => $request->user()->id,
            'station_id' => $request->station_id,
            'session_id' => $request->session_id,
            'category'   => $request->input('category', 'Other'),
            'subject'    => $request->subject,
            'message'    => $request->message,
            'status'     => 'Open',
        ]);

        return $this->successResponse('تم إرسال تذكرة الدعم بنجاح.', $ticket, 201);
    }

    public function notifications(Request $request)
    {
        $list = Notification::where('user_id', $request->user()->id)->latest()->get();
        return $this->successResponse('تم جلب الإشعارات بنجاح.', $list);
    }

    public function markNotificationRead(Request $request, $id)
    {
        Notification::where('user_id', $request->user()->id)->where('id', $id)->update([
            'is_read' => true,
            'read_at' => now(),
        ]);

        return $this->successResponse('تم تحديد الإشعار كمقروء.');
    }

    public function markAllNotificationsRead(Request $request)
    {
        Notification::where('user_id', $request->user()->id)->update([
            'is_read' => true,
            'read_at' => now(),
        ]);

        return $this->successResponse('تم تحديد جميع الإشعارات كمقروءة.');
    }

    // =========================================================================
    // 7. عمليات مدير المحطة والمشرف العام (Admin & Station Manager APIs)
    // =========================================================================

    public function dashboardStats(Request $request)
    {
        $this->syncRealTimeSessions();

        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'reports.view')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $managerStationId = $this->getManagerStationId($user);
        $pricing = $this->getPricingSettings();

        if ($managerStationId !== null) {
            $stats = [
                'users_count'        => User::count(),
                'stations_count'     => $managerStationId > 0 ? 1 : 0,
                'chargers_count'     => Charger::where('station_id', $managerStationId)->count(),
                'reservations_count' => Reservation::where('station_id', $managerStationId)->count(),
                'active_sessions'    => ChargingSession::where('charging_status', 'InProgress')
                                            ->whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId))->count(),
                'total_energy_kwh'   => round(ChargingSession::whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId))->sum('energy_delivered_kwh'), 2),
                'total_revenue_syp'  => round(Payment::where('status', 'Paid')
                                            ->whereHas('session.reservation', fn ($q) => $q->where('station_id', $managerStationId))->sum('total_amount'), 0),
                'pricing'            => $pricing,
            ];
        } else {
            $stats = [
                'users_count'        => User::count(),
                'stations_count'     => Station::count(),
                'chargers_count'     => Charger::count(),
                'reservations_count' => Reservation::count(),
                'active_sessions'    => ChargingSession::where('charging_status', 'InProgress')->count(),
                'total_energy_kwh'   => round(ChargingSession::sum('energy_delivered_kwh'), 2),
                'total_revenue_syp'  => round(Payment::where('status', 'Paid')->sum('total_amount'), 0),
                'pricing'            => $pricing,
            ];
        }

        return $this->successResponse('تم جلب إحصائيات لوحة التحكم محدثة حسب الزمن الفعلي بنجاح.', $stats);
    }

    public function sessionsNeedingStop(Request $request)
    {
        $this->syncRealTimeSessions();

        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'sessions.view')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $managerStationId = $this->getManagerStationId($user);
        $query = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.charger'])
            ->where('charging_status', 'InProgress')
            ->whereColumn('current_soc', '>=', 'target_soc');

        if ($managerStationId !== null) {
            $query->whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId));
        }

        return $this->successResponse('تم جلب الجلسات التي وصلت للهدف وتحتاج إيقافاً.', $query->get());
    }

    public function startCharging(Request $request, $reservationId)
    {
        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'sessions.create')) {
            return $this->errorResponse('غير مصرح لك بتنفيذ هذا الإجراء.', 403);
        }

        $reservation = Reservation::with(['vehicle', 'charger', 'user'])->findOrFail($reservationId);

        if (!$this->canManageStation($user, $reservation->station_id)) {
            return $this->errorResponse('عذراً، لا يمكنك بدء الشحن لحجز في محطة أخرى غير محطتك المخصصة.', 403);
        }

        if ($reservation->status !== 'Confirmed') {
            return $this->errorResponse('الحجز ليس مؤكداً.', 400);
        }

        $charger = $reservation->charger;
        if (in_array($charger->status, ['OutOfService', 'Out of Service', 'Maintenance', 'Busy', 'Charging Completed'])) {
            return $this->errorResponse('لا يمكن بدء جلسة على شاحن مشغول أو خارج الخدمة.', 400);
        }

        $vehicle = $reservation->vehicle;
        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);

        if ($actualPower <= 0) {
            return $this->errorResponse('القدرة الفعلية للشحن يجب أن تكون أكبر من صفر.', 400);
        }

        $unitPriceSyp = app(ChargingAutomationService::class)->getUnitPriceForCharger($charger);

        $session = ChargingSession::create([
            'reservation_id'       => $reservation->id,
            'actual_start_time'    => Carbon::now(),
            'current_soc'          => $reservation->current_soc_at_booking,
            'target_soc'           => $reservation->target_soc,
            'energy_delivered_kwh' => 0,
            'actual_power_kw'      => $actualPower,
            'price_per_kwh'        => $unitPriceSyp,
            'charging_status'      => 'InProgress',
        ]);

        $charger->update(['status' => 'Busy']);

        Reservation::where('user_id', $reservation->user_id)
            ->whereIn('status', ['NoShow', 'Cancelled'])
            ->update(['status' => 'Cancelled', 'cancellation_reason' => 'ClearedBySession']);

        if ($reservation->user) {
            $reservation->user->update(['no_show_count' => 0]);
        }

        FCMService::sendAndSave(
            $reservation->user_id,
            '⚡ بدأت جلسة شحن مركبتك',
            "بدأ شحن سيارتك ({$vehicle->manufacturer} {$vehicle->model}) على الشاحن ({$charger->code}) بقدرة {$actualPower} kW.",
            'ChargingStarted',
            true
        );

        return $this->successResponse('تم تأكيد وصول المركبة وبدء جلسة الشحن بنجاح.', $session, 201);
    }

    public function stopCharging(Request $request, $sessionId)
    {
        $this->syncRealTimeSessions();

        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'sessions.update')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $session = ChargingSession::with(['reservation.charger', 'reservation'])->findOrFail($sessionId);

        if (!$this->canManageStation($user, $session->reservation->station_id ?? null)) {
            return $this->errorResponse('عذراً، لا يمكنك إيقاف جلسة في محطة أخرى.', 403);
        }

        if ($session->charging_status !== 'InProgress') {
            return $this->errorResponse('الجلسة منتهية بالفعل.', 400);
        }

        $now = Carbon::now();
        $charger = $session->reservation->charger;
        $pricing = $this->getPricingSettings();

        $pricePerKwhSyp = $session->price_per_kwh !== null
            ? (float) $session->price_per_kwh
            : (float) ($charger->type === 'AC' ? $pricing->ac_price_syp : $pricing->dc_price_syp);

        $energyCostSyp = round($session->energy_delivered_kwh * $pricePerKwhSyp, 0);
        $graceEnd = $now->copy()->addMinutes(10);

        $session->update([
            'charging_status'       => 'Completed',
            'actual_end_time'       => $now,
            'session_end_reason'    => $request->input('reason', 'TargetReached'),
            'grace_period_end_time' => $graceEnd,
            'final_cost'            => $energyCostSyp,
        ]);

        $session->reservation->update(['status' => 'Completed']);
        $charger->update(['status' => 'Charging Completed']);

        FCMService::sendAndSave(
            $session->reservation->user_id,
            '✅ اكتمل شحن مركبتك (مهلة السماح 10 دقائق)',
            "انتهى شحن مركبتك على الشاحن ({$charger->code}). تكلفة الطاقة: " . number_format($energyCostSyp) . " ل.س. يرجى إخلاء الموقف قبل الساعة {$graceEnd->format('H:i')} لتجنب غرامة التأخير.",
            'ChargingCompleted',
            true
        );

        return $this->successResponse('تم إيقاف الشحن وبدأت مهلة السماح (10 دقائق).', $session);
    }

    public function confirmDeparture(Request $request, $sessionId)
    {
        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'sessions.update')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $session = ChargingSession::with('reservation.charger')->findOrFail($sessionId);

        if (!$this->canManageStation($user, $session->reservation->station_id ?? null)) {
            return $this->errorResponse('عذراً، لا يمكنك تأكيد مغادرة مركبة في محطة أخرى.', 403);
        }

        if ($session->charging_status !== 'Completed') {
            return $this->errorResponse('يجب إيقاف الشحن أولاً قبل تأكيد المغادرة.', 400);
        }

        if ($session->vacated_at !== null) {
            return $this->errorResponse('تم تأكيد مغادرة السيارة مسبقاً.', 400);
        }

        $now = Carbon::now();
        $gracePeriodEnd = Carbon::parse($session->grace_period_end_time);
        $pricing = $this->getPricingSettings();
        $overstayFee = 0;

        if ($now->greaterThan($gracePeriodEnd)) {
            $overstayMinutes = $gracePeriodEnd->diffInMinutes($now);
            $overstayFee = ceil($overstayMinutes / 5) * $pricing->overstay_fee_syp;
        }

        $energyCost = round($session->final_cost, 0);
        $finalCost = round($energyCost + $overstayFee, 0);

        $session->update([
            'vacated_at'           => $now,
            'overstay_fee_accrued' => $overstayFee,
            'final_cost'           => $finalCost,
        ]);

        $payment = Payment::updateOrCreate(
            ['session_id' => $session->id],
            [
                'user_id'      => $session->reservation->user_id,
                'energy_cost'  => $energyCost,
                'overstay_fee' => $overstayFee,
                'total_amount' => $finalCost,
                'status'       => 'Pending',
            ]
        );

        FCMService::sendAndSave(
            $session->reservation->user_id,
            '🧾 فاتورة جلسة الشحن جاهزة للسداد',
            "تم تأكيد مغادرة المركبة. إجمالي الفاتورة النهائي: " . number_format($finalCost) . " ل.س.",
            'ChargingCompleted',
            true
        );

        return $this->successResponse('تم تأكيد المغادرة وإصدار الفاتورة النهائية.', [
            'session' => $session,
            'payment' => $payment,
        ]);
    }

    public function markNoShow(Request $request, $reservationId)
    {
        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'reservations.update')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $reservation = Reservation::with('user')->findOrFail($reservationId);
        if (!$this->canManageStation($user, $reservation->station_id)) {
            return $this->errorResponse('عذراً، لا تملك صلاحية تعديل حجوزات محطة أخرى.', 403);
        }

        if ($reservation->status !== 'Confirmed') {
            return $this->errorResponse('الحجز ليس في حالة تأكيد.', 400);
        }

        $type = $request->input('type', 'NoShow');
        $reservation->update([
            'status'              => $type === 'LateArrival' ? 'Cancelled' : 'NoShow',
            'cancelled_by'        => 'Manager',
            'cancellation_reason' => $type,
            'cancelled_at'        => Carbon::now(),
        ]);

        if ($reservation->user) {
            $reservation->user->increment('no_show_count');
        }

        $this->releaseChargerIfNoOtherBookings((int) $reservation->charger_id);

        return $this->successResponse("تم تسجيل ({$type}) وتحرير الشاحن.", $reservation);
    }

    public function resetUserNoShow(Request $request, $userId)
    {
        if (!$this->isManagerOrAdmin($request->user()) && !$this->hasAdminPermission($request->user(), 'users.update')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        Reservation::where('user_id', $userId)
            ->whereIn('status', ['NoShow', 'Cancelled'])
            ->update(['status' => 'Cancelled', 'cancellation_reason' => 'ResetByAdmin']);

        User::where('id', $userId)->update(['no_show_count' => 0]);

        return $this->successResponse('تم تصفير عداد الغياب المتتالي وإعادة تفعيل المستخدم بنجاح.', [
            'user_id'       => (int) $userId,
            'no_show_count' => 0,
        ]);
    }

    public function adminTopupWallet(Request $request, $userId)
    {
        $adminUser = $request->user();
        if (!$this->isManagerOrAdmin($adminUser) && !$this->hasAdminPermission($adminUser, 'payments.create')) {
            return $this->errorResponse('غير مصرح لك بهذا الإجراء.', 403);
        }

        $request->validate(['amount' => 'required|numeric|min:1000']);
        $amountToTopup = (float) $request->amount;

        if (!$this->isSuperAdmin($adminUser) && (int) $adminUser->getRawOriginal('is_admin') === 1) {
            if ((int) $userId === (int) $adminUser->id) {
                return $this->errorResponse('لا يمكن لمدير المحطة شحن عهدته لنفسه.', 403);
            }
            $managerWallet = Wallet::firstOrCreate(['user_id' => $adminUser->id], ['balance' => 0]);
            if ($managerWallet->balance < $amountToTopup) {
                return $this->errorResponse('رصيد العهدة النقدية المتاح لديك (' . number_format($managerWallet->balance) . ' ل.س) لا يكفي لشحن هذا المبلغ.', 400);
            }
            $managerWallet->balance -= $amountToTopup;
            $managerWallet->save();

            WalletTransaction::create([
                'wallet_id'     => $managerWallet->id,
                'type'          => 'ManagerAllocationDeduct',
                'amount'        => $amountToTopup,
                'balance_after' => $managerWallet->balance,
                'reference'     => 'خصم عهدة مقابل شحن حساب مستخدم رقم #' . $userId,
            ]);
        }

        $targetUser = User::findOrFail($userId);
        $wallet = Wallet::firstOrCreate(['user_id' => $targetUser->id], ['balance' => 0]);
        $wallet->balance += $amountToTopup;
        $wallet->save();

        WalletTransaction::create([
            'wallet_id'     => $wallet->id,
            'type'          => 'Deposit',
            'amount'        => $amountToTopup,
            'balance_after' => $wallet->balance,
            'reference'     => 'تعبئة نقدية بواسطة: ' . $adminUser->full_name,
        ]);

        FCMService::sendAndSave(
            $targetUser->id,
            '💵 تم شحن محفظتك النقدية',
            'تم إيداع مبلغ ' . number_format($amountToTopup) . ' ل.س في محفظتك بنجاح.',
            'General',
            true
        );

        return $this->successResponse('تم شحن محفظة المستخدم بنجاح.', $wallet);
    }

    public function updatePricing(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'pricing.update')) {
            return $this->errorResponse('تعديل التسعيرة العامة مخصص للمشرف العام فقط.', 403);
        }

        $request->validate([
            'ac_price_syp'     => 'required|numeric|min:100',
            'dc_price_syp'     => 'required|numeric|min:100',
            'overstay_fee_syp' => 'required|numeric|min:0',
        ]);

        $first = DB::table('pricing')->first();
        if ($first) {
            DB::table('pricing')->where('id', $first->id)->update([
                'ac_price_syp'     => $request->ac_price_syp,
                'dc_price_syp'     => $request->dc_price_syp,
                'overstay_fee_syp' => $request->overstay_fee_syp,
                'updated_at'       => now(),
            ]);
        } else {
            DB::table('pricing')->insert([
                'ac_price_syp'     => $request->ac_price_syp,
                'dc_price_syp'     => $request->dc_price_syp,
                'overstay_fee_syp' => $request->overstay_fee_syp,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
        }

        return $this->successResponse('تم تحديث تسعيرة الكيلوواط الساعي وغرامة التأخير بنجاح.', $this->getPricingSettings());
    }

    public function storeCharger(Request $request)
    {
        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'chargers.create')) {
            return $this->errorResponse('غير مصرح لك بإضافة شواحن.', 403);
        }

        $request->validate([
            'station_id'       => 'required|exists:stations,id',
            'code'             => 'required|string|max:100',
            'manufacturer'     => 'nullable|string|max:100',
            'model'            => 'nullable|string|max:100',
            'serial_number'    => 'nullable|string|max:100',
            'firmware_version' => 'nullable|string|max:50',
            'type'             => 'required|in:AC,DC',
            'max_power_kw'     => 'required|numeric|min:1',
            'connector_type'   => 'required|in:Type 2,CCS2,CHAdeMO',
        ]);

        if (!$this->canManageStation($user, $request->station_id)) {
            return $this->errorResponse('عذراً، يمكنك إضافة شواحن في محطتك المخصصة فقط.', 403);
        }

        $charger = Charger::create([
            'station_id'       => $request->station_id,
            'code'             => $request->code,
            'manufacturer'     => $request->manufacturer,
            'model'            => $request->model,
            'serial_number'    => $request->serial_number,
            'firmware_version' => $request->firmware_version,
            'type'             => $request->type,
            'max_power_kw'     => $request->max_power_kw,
            'status'           => 'Available',
        ]);

        Connector::create([
            'charger_id'       => $charger->id,
            'connector_number' => 1,
            'connector_type'   => $request->connector_type,
            'power_type'       => $request->type,
            'max_power_kw'     => $request->max_power_kw,
            'status'           => 'Available',
        ]);

        return $this->successResponse('تمت إضافة الشاحن والمقبس بنجاح.', $charger->load('connectors'), 201);
    }

    public function updateChargerStatus(Request $request, $chargerId)
    {
        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'chargers.update')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $request->validate(['status' => 'required|in:Available,OutOfService,Maintenance']);
        $charger = Charger::findOrFail($chargerId);

        if (!$this->canManageStation($user, $charger->station_id)) {
            return $this->errorResponse('عذراً، لا تملك صلاحية تغيير حالة شاحن في محطة أخرى.', 403);
        }

        $charger->update(['status' => $request->status]);

        $cancelledCount = 0;
        if (in_array($request->status, ['Maintenance', 'OutOfService'])) {
            $cancelledCount = app(ChargingAutomationService::class)->cancelReservationsForUnavailableCharger($charger);
        }

        $msg = "تم تحديث حالة الشاحن {$charger->code} إلى {$request->status}.";
        if ($cancelledCount > 0) {
            $msg .= " وتم إلغاء ({$cancelledCount}) حجز مؤكد تلقائياً (ChargerUnavailable) وإشعار السائقين.";
        }

        return $this->successResponse($msg, [
            'charger'                => $charger,
            'cancelled_reservations' => $cancelledCount,
        ]);
    }

    public function allTickets(Request $request)
    {
        if (!$this->canAccessSupportTickets($request->user())) {
            return $this->errorResponse('قسم الشكاوى مخصص للمشرف العام وموظفي الدعم الفني فقط.', 403);
        }

        return $this->successResponse(
            'تم جلب جميع تذاكر الدعم.',
            Report::with(['user', 'assignee', 'station'])->latest()->get()
        );
    }

    public function replyTicket(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'tickets.update') && !$this->canAccessSupportTickets($request->user())) {
            return $this->errorResponse('الرد على الشكاوى مخصص للمشرف العام وموظفي الدعم الفني فقط.', 403);
        }

        $request->validate(['admin_reply' => 'required|string']);
        $report = Report::findOrFail($id);
        $report->update([
            'admin_reply' => $request->admin_reply,
            'status'      => 'Resolved',
        ]);

        FCMService::sendAndSave(
            $report->user_id,
            '💬 رد الإدارة على تذكرة الدعم الخاصة بك',
            "رد الإدارة: {$request->admin_reply}",
            'TicketUpdated',
            true
        );

        return $this->successResponse('تم إرسال الرد للمستخدم بنجاح.', $report);
    }

    public function sendEmergencyBroadcast(Request $request)
    {
        $user = $request->user();
        if (!$this->isManagerOrAdmin($user)) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $request->validate([
            'station_id' => 'nullable|exists:stations,id',
            'title'      => 'required|string|max:255',
            'body'       => 'required|string',
        ]);

        $targetStationId = $this->isSuperAdmin($user) ? $request->station_id : $this->getManagerStationId($user);

        if (!empty($targetStationId) && $targetStationId > 0) {
            $userIds = Reservation::where('station_id', $targetStationId)
                ->whereIn('status', ['Confirmed', 'Completed'])
                ->pluck('user_id')
                ->unique();
        } else {
            $userIds = User::pluck('id');
        }

        foreach ($userIds as $uid) {
            FCMService::sendAndSave((int) $uid, '🚨 تنبيه طارئ: ' . $request->title, $request->body, 'Emergency', true);
        }

        return $this->successResponse('تم بث الإنذار الطارئ بنجاح.', ['recipients_count' => $userIds->count()]);
    }

    public function reports(Request $request)
    {
        $this->syncRealTimeSessions();

        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'reports.view')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $managerStationId = $this->getManagerStationId($user);
        $stationId = ($managerStationId !== null) ? $managerStationId : $request->input('station_id');
        $fromDate  = $request->input('from_date');
        $toDate    = $request->input('to_date');

        $sessionsQ = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.station', 'reservation.charger', 'payment']);
        if ($stationId) $sessionsQ->whereHas('reservation', fn ($q) => $q->where('station_id', $stationId));
        if ($fromDate)  $sessionsQ->whereDate('created_at', '>=', $fromDate);
        if ($toDate)    $sessionsQ->whereDate('created_at', '<=', $toDate);
        $sessions = $sessionsQ->orderBy('id', 'desc')->get();

        $paymentsQ = Payment::with('user');
        if ($stationId) $paymentsQ->whereHas('session.reservation', fn ($q) => $q->where('station_id', $stationId));
        if ($fromDate)  $paymentsQ->whereDate('created_at', '>=', $fromDate);
        if ($toDate)    $paymentsQ->whereDate('created_at', '<=', $toDate);
        $payments = $paymentsQ->orderBy('id', 'desc')->get();

        return $this->successResponse('تم جلب التقارير الإدارية بنجاح.', [
            'summary' => [
                'total_users'      => User::count(),
                'total_stations'   => $stationId ? 1 : Station::count(),
                'sessions_count'   => $sessions->count(),
                'total_energy_kwh' => round($sessions->sum('energy_delivered_kwh'), 2),
                'paid_revenue_syp' => round($payments->where('status', 'Paid')->sum('total_amount'), 0),
            ],
            'sessions_report' => $sessions,
            'payments_report' => $payments,
        ]);
    }

    // =========================================================================
    // 8. إدارة الأدوار والصلاحيات وحسابات الإدارة (RBAC - Spatie Permission)
    // =========================================================================

    private function ensureRbacDefaults(): string
    {
        $guard = DB::table('roles')->value('guard_name') ?? 'web';

        $defaultPermissions = [
            'users.view', 'users.create', 'users.update', 'users.delete',
            'stations.view', 'stations.create', 'stations.update', 'stations.delete',
            'chargers.view', 'chargers.create', 'chargers.update', 'chargers.delete',
            'reservations.view', 'reservations.create', 'reservations.update', 'reservations.delete',
            'sessions.view', 'sessions.create', 'sessions.update', 'sessions.delete',
            'pricing.view', 'pricing.create', 'pricing.update', 'pricing.delete',
            'payments.view', 'payments.create', 'payments.update', 'payments.delete',
            'tickets.view', 'tickets.create', 'tickets.update', 'tickets.delete',
            'roles.view', 'roles.create', 'roles.update', 'roles.delete',
            'reports.view',
        ];

        foreach ($defaultPermissions as $permName) {
            if (!DB::table('permissions')->where('name', $permName)->exists()) {
                DB::table('permissions')->insert([
                    'name'       => $permName,
                    'guard_name' => $guard,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $fixedRoles = [
            'super-admin'     => $defaultPermissions,
            'station-manager' => [
                'users.view', 'stations.view', 'chargers.view', 'chargers.create', 'chargers.update',
                'reservations.view', 'reservations.update', 'sessions.view', 'sessions.create', 'sessions.update',
                'payments.view', 'payments.create', 'reports.view',
            ],
            'support-staff'   => [
                'users.view', 'reservations.view', 'sessions.view',
                'tickets.view', 'tickets.update',
            ],
            'ev-user'         => [
                'stations.view', 'chargers.view', 'reservations.view', 'reservations.create',
                'sessions.view', 'payments.view', 'payments.create', 'tickets.view', 'tickets.create',
            ],
        ];

        foreach ($fixedRoles as $roleName => $perms) {
            $roleRow = DB::table('roles')->where('name', $roleName)->first();
            $roleId = $roleRow ? $roleRow->id : DB::table('roles')->insertGetId([
                'name'       => $roleName,
                'guard_name' => $guard,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (!DB::table('role_has_permissions')->where('role_id', $roleId)->exists()) {
                $permIds = DB::table('permissions')->whereIn('name', $perms)->pluck('id');
                foreach ($permIds as $pid) {
                    DB::table('role_has_permissions')->updateOrInsert([
                        'role_id'       => $roleId,
                        'permission_id' => $pid,
                    ]);
                }
            }
        }

        return $guard;
    }

    public function adminsIndex(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'users.view')) {
            return $this->errorResponse('غير مصرح لك بعرض حسابات الإدارة.', 403);
        }

        $this->ensureRbacDefaults();

        $admins = User::where('is_admin', '>=', 1)
            ->orderBy('id', 'desc')
            ->get()
            ->map(function ($admin) {
                $roleNames = DB::table('model_has_roles')
                    ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
                    ->where('model_has_roles.model_id', $admin->id)
                    ->pluck('roles.name')
                    ->toArray();

                if (empty($roleNames)) {
                    $roleNames = [(int) $admin->getRawOriginal('is_admin') === 2 ? 'super-admin' : 'station-manager'];
                }

                return [
                    'id'         => $admin->id,
                    'full_name'  => $admin->full_name,
                    'email'      => $admin->email,
                    'phone'      => $admin->phone,
                    'status'     => $admin->status,
                    'is_admin'   => (int) $admin->getRawOriginal('is_admin'),
                    'station_id' => $admin->station_id,
                    'roles'      => $roleNames,
                    'created_at' => $admin->created_at,
                ];
            });

        return $this->successResponse('تم جلب قائمة حسابات الإدارة بنجاح.', $admins);
    }

    public function storeAdmin(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'users.create')) {
            return $this->errorResponse('إنشاء حسابات الإدارة مخصص لمن يملك صلاحية users.create.', 403);
        }

        $this->ensureRbacDefaults();

        $request->validate([
            'full_name'  => 'required|string|max:255',
            'email'      => 'required|email|unique:users,email',
            'phone'      => 'nullable|string|unique:users,phone',
            'password'   => 'required|string|min:6',
            'role'       => 'required|string|exists:roles,name',
            'station_id' => 'required_if:role,station-manager|nullable|exists:stations,id',
        ]);

        $isAdminLevel = match ($request->role) {
            'super-admin' => 2,
            'ev-user'     => 0,
            default       => 1,
        };

        $admin = new User();
        $admin->full_name  = $request->full_name;
        $admin->email      = strtolower(trim($request->email));
        $admin->phone      = $request->phone;
        $admin->password   = Hash::make($request->password);
        $admin->status     = 'active';
        $admin->is_admin   = $isAdminLevel;
        $admin->station_id = ($request->role === 'station-manager') ? $request->station_id : null;
        $admin->save();

        $roleRow = DB::table('roles')->where('name', $request->role)->first();
        if ($roleRow) {
            DB::table('model_has_roles')->updateOrInsert([
                'role_id'    => $roleRow->id,
                'model_type' => User::class,
                'model_id'   => $admin->id,
            ]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        Wallet::firstOrCreate(['user_id' => $admin->id], ['balance' => 0]);

        return $this->successResponse('تم إنشاء الحساب الإداري وتعيين الدور بنجاح.', [
            'id'         => $admin->id,
            'full_name'  => $admin->full_name,
            'email'      => $admin->email,
            'role'       => $request->role,
            'station_id' => $admin->station_id,
        ], 201);
    }

    public function updateAdminRoles(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'users.update')) {
            return $this->errorResponse('تعديل أدوار المشرفين غير مصرح به.', 403);
        }

        $this->ensureRbacDefaults();

        $request->validate([
            'roles'      => 'required|array|min:1',
            'roles.*'    => 'string|exists:roles,name',
            'station_id' => 'nullable|exists:stations,id',
        ]);

        $admin = User::findOrFail($id);
        $rolesList = $request->roles;

        $isAdminLevel = in_array('super-admin', $rolesList, true)
            ? 2
            : (count(array_diff($rolesList, ['ev-user'])) > 0 ? 1 : 0);

        $admin->is_admin = $isAdminLevel;
        if ($request->has('station_id')) {
            $admin->station_id = in_array('station-manager', $rolesList, true) ? $request->station_id : null;
        }
        $admin->save();

        DB::table('model_has_roles')->where('model_id', $admin->id)->delete();
        $roleIds = DB::table('roles')->whereIn('name', $rolesList)->pluck('id');
        foreach ($roleIds as $rid) {
            DB::table('model_has_roles')->insert([
                'role_id'    => $rid,
                'model_type' => User::class,
                'model_id'   => $admin->id,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse('تم تحديث أدوار وصلاحيات الحساب الإداري بنجاح.', [
            'id'         => $admin->id,
            'full_name'  => $admin->full_name,
            'roles'      => $rolesList,
            'station_id' => $admin->station_id,
        ]);
    }

    public function destroyAdmin(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'users.delete')) {
            return $this->errorResponse('حذف الحسابات الإدارية غير مصرح به.', 403);
        }

        $admin = User::findOrFail($id);

        if ((int) $admin->id === (int) $request->user()->id) {
            return $this->errorResponse('لا يمكنك تعطيل أو حذف حسابك الإداري الحالي.', 400);
        }

        $admin->update(['status' => 'deleted', 'is_admin' => 0]);
        DB::table('model_has_roles')->where('model_id', $admin->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse('تم تعطيل الحساب الإداري وسحب صلاحياته بنجاح.');
    }

    public function permissionsIndex(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'roles.view')) {
            return $this->errorResponse('غير مصرح لك بعرض قائمة الصلاحيات.', 403);
        }

        $this->ensureRbacDefaults();

        $grouped = DB::table('permissions')
            ->orderBy('id')
            ->get()
            ->groupBy(function ($perm) {
                return explode('.', $perm->name)[0] ?? 'general';
            });

        return $this->successResponse('تم جلب كافة الصلاحيات مجمعة حسب المورد بنجاح.', $grouped);
    }

    public function rolesIndex(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'roles.view')) {
            return $this->errorResponse('غير مصرح لك بعرض الأدوار.', 403);
        }

        $this->ensureRbacDefaults();

        $roles = DB::table('roles')->orderBy('id')->get()->map(function ($role) {
            $perms = DB::table('role_has_permissions')
                ->join('permissions', 'role_has_permissions.permission_id', '=', 'permissions.id')
                ->where('role_has_permissions.role_id', $role->id)
                ->pluck('permissions.name');

            return [
                'id'          => $role->id,
                'name'        => $role->name,
                'is_default'  => in_array($role->name, ['super-admin', 'station-manager', 'support-staff', 'ev-user'], true),
                'permissions' => $perms,
            ];
        });

        return $this->successResponse('تم جلب قائمة الأدوار وصلاحياتها بنجاح.', $roles);
    }

    public function storeRole(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'roles.create')) {
            return $this->errorResponse('إنشاء الأدوار غير مصرح به.', 403);
        }

        $guard = $this->ensureRbacDefaults();

        $request->validate([
            'name'          => 'required|string|max:100|unique:roles,name',
            'permissions'   => 'required|array|min:1',
            'permissions.*' => 'string|exists:permissions,name',
        ]);

        $roleId = DB::table('roles')->insertGetId([
            'name'       => trim($request->name),
            'guard_name' => $guard,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permIds = DB::table('permissions')->whereIn('name', $request->permissions)->pluck('id');
        foreach ($permIds as $pid) {
            DB::table('role_has_permissions')->insert([
                'role_id'       => $roleId,
                'permission_id' => $pid,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse('تم إنشاء الدور المخصص وربط الصلاحيات بنجاح.', [
            'id'          => $roleId,
            'name'        => trim($request->name),
            'permissions' => $request->permissions,
        ], 201);
    }

    public function updateRole(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'roles.update')) {
            return $this->errorResponse('تعديل الأدوار غير مصرح به.', 403);
        }

        $this->ensureRbacDefaults();
        $role = DB::table('roles')->where('id', $id)->first();
        if (!$role) {
            return $this->errorResponse('الدور غير موجود.', 404);
        }

        $request->validate([
            'name'          => 'sometimes|string|max:100|unique:roles,name,' . $role->id,
            'permissions'   => 'sometimes|array|min:1',
            'permissions.*' => 'string|exists:permissions,name',
        ]);

        $fixedNames = ['super-admin', 'station-manager', 'support-staff', 'ev-user'];
        if ($request->filled('name') && in_array($role->name, $fixedNames, true) && $request->name !== $role->name) {
            return $this->errorResponse('لا يمكن تغيير اسم الأدوار الافتراضية الثابتة في النظام.', 422);
        }

        $newName = $request->filled('name') ? trim($request->name) : $role->name;
        DB::table('roles')->where('id', $role->id)->update([
            'name'       => $newName,
            'updated_at' => now(),
        ]);

        if ($request->has('permissions')) {
            DB::table('role_has_permissions')->where('role_id', $role->id)->delete();
            $permIds = DB::table('permissions')->whereIn('name', $request->permissions)->pluck('id');
            foreach ($permIds as $pid) {
                DB::table('role_has_permissions')->insert([
                    'role_id'       => $role->id,
                    'permission_id' => $pid,
                ]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $updatedPerms = DB::table('role_has_permissions')
            ->join('permissions', 'role_has_permissions.permission_id', '=', 'permissions.id')
            ->where('role_has_permissions.role_id', $role->id)
            ->pluck('permissions.name');

        return $this->successResponse('تم تحديث الدور وصلاحياته بنجاح.', [
            'id'          => $role->id,
            'name'        => $newName,
            'permissions' => $updatedPerms,
        ]);
    }

    public function destroyRole(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'roles.delete')) {
            return $this->errorResponse('حذف الأدوار غير مصرح به.', 403);
        }

        $this->ensureRbacDefaults();
        $role = DB::table('roles')->where('id', $id)->first();
        if (!$role) {
            return $this->errorResponse('الدور غير موجود.', 404);
        }

        $fixedNames = ['super-admin', 'station-manager', 'support-staff', 'ev-user'];
        if (in_array($role->name, $fixedNames, true)) {
            return $this->errorResponse('لا يمكن حذف الأدوار الافتراضية الأساسية للنظام.', 422);
        }

        $hasAssignedUsers = DB::table('model_has_roles')->where('role_id', $role->id)->exists();
        if ($hasAssignedUsers) {
            return $this->errorResponse('لا يمكن حذف هذا الدور لأنه مرتبط بمستخدمين حاليين (FR-012).', 422);
        }

        DB::table('role_has_permissions')->where('role_id', $role->id)->delete();
        DB::table('roles')->where('id', $role->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse('تم حذف الدور المخصص بنجاح.');
    }
}
