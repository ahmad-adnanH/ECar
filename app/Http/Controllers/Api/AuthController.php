<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Wallet;
use App\Services\FCMService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Role;

class AuthController extends Controller
{
    public function me(Request $request)
    {
        $user = $request->user()->load(['wallet', 'vehicles']);

        return response()->json([
            'success' => true,
            'message' => 'تم جلب بيانات المستخدم بنجاح',
            'data'    => $user,
            'user'    => $user,
        ], 200);
    }

    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'full_name' => 'required|string|max:255',
            'phone'     => 'required|string|max:30|unique:users,phone',
            'password'  => 'required|string|min:6',
            'email'     => 'nullable|string|email|max:255|unique:users,email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في التحقق من البيانات المدخلة',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $user = User::create([
            'full_name' => $request->full_name,
            'phone'     => trim($request->phone),
            'email'     => $request->email ? strtolower(trim($request->email)) : null,
            'password'  => Hash::make($request->password),
            'status'    => 'active',
            'is_admin'  => 0,
        ]);

        if (Schema::hasTable('roles')) {
            $guard = config('auth.defaults.guard', 'web');
            Role::firstOrCreate(['name' => 'ev-user', 'guard_name' => $guard]);
            $user->assignRole('ev-user');
        }

        Wallet::firstOrCreate(['user_id' => $user->id], ['balance' => 0]);

        // توليد وإرسال رمز OTP لتفعيل رقم الهاتف (Notes On Final May26 - 4.1)
        $otpCode = (string) random_int(100000, 999999);
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->phone],
            ['token' => $otpCode, 'created_at' => now()]
        );

        FCMService::sendAndSave(
            $user->id,
            '🔐 رمز التحقق لتفعيل حسابك (OTP)',
            "رمز التحقق الخاص بك لتأكيد رقم الهاتف هو: <b>{$otpCode}</b> (صالح لمدة 15 دقيقة).",
            'SecurityAlert',
            !empty($user->email)
        );

        return response()->json([
            'success' => true,
            'message' => 'تم إنشاء الحساب بنجاح. يرجى تأكيد رقم الهاتف برمز التحقق (OTP) قبل تسجيل الدخول.',
            'data'    => [
                'requires_otp' => true,
                'phone'        => $user->phone,
                'user'         => $user->load('wallet'),
            ],
        ], 201);
    }

    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone'    => 'required|string',
            'password' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'يرجى إدخال رقم الهاتف وكلمة المرور',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $user = User::where('phone', trim($request->phone))->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'رقم الهاتف أو كلمة المرور غير صحيحة',
                'errors'  => [],
            ], 401);
        }

        if ($user->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'حسابك غير مفعل أو موقوف حالياً',
                'errors'  => [],
            ], 403);
        }

        // التحقق الإلزامي من تفعيل رقم الهاتف قبل إصدار التوكن
        if (is_null($user->phone_verified_at)) {
            return response()->json([
                'success' => false,
                'message' => 'يرجى إتمام التحقق من رقم الهاتف عبر رمز OTP أولاً (/api/v1/auth/verify-otp).',
                'errors'  => ['requires_otp' => true, 'phone' => $user->phone],
            ], 403);
        }

        $token = $user->createToken('EV_Charging_Token')->accessToken;
        $loadedUser = $user->load('wallet');

        return response()->json([
            'success'      => true,
            'message'      => 'تم تسجيل الدخول بنجاح',
            'token'        => $token,
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'user'         => $loadedUser,
            'data'         => [
                'token'      => $token,
                'token_type' => 'Bearer',
                'user'       => $loadedUser,
            ],
        ], 200);
    }

    public function logout(Request $request)
    {
        if ($request->user() && $request->user()->token()) {
            $request->user()->token()->revoke();
        }

        return response()->json([
            'success' => true,
            'message' => 'تم تسجيل الخروج بنجاح',
            'data'    => [],
        ], 200);
    }
}
