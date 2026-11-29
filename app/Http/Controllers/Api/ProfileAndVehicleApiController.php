<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChargingSession;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\FCMService;
use App\Traits\ApiPortalHelpers;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class ProfileAndVehicleApiController extends Controller
{
    use ApiPortalHelpers;

    // =========================================================================
    // 1. التحقق من OTP، استعادة كلمة المرور، والملف الشخصي (Profile & Auth OTP)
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
    // 2. إدارة المركبات الكهربائية (Vehicles CRUD + Default)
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
}
