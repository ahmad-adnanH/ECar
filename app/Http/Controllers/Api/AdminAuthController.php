<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Role;

class AdminAuthController extends Controller
{
    private function checkAndSyncAdminRole(User $user): bool
    {
        $adminLevel = (int) $user->getRawOriginal('is_admin');
        $isKnownAdminEmail = in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com']);

        if (Schema::hasTable('roles')) {
            $guard = config('auth.defaults.guard', 'web');

            if (($adminLevel === 2 || $isKnownAdminEmail) && !$user->hasRole('super-admin')) {
                Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => $guard]);
                $user->assignRole('super-admin');
            } elseif ($adminLevel === 1 && !$user->roles()->where('name', '!=', 'ev-user')->exists()) {
                Role::firstOrCreate(['name' => 'station-manager', 'guard_name' => $guard]);
                $user->assignRole('station-manager');
            }

            if ($user->roles()->where('name', '!=', 'ev-user')->exists()) {
                return true;
            }
        }

        return $adminLevel >= 1 || $isKnownAdminEmail;
    }

    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'يرجى إدخال البريد الإلكتروني وكلمة المرور بشكل صحيح',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $user = User::where('email', strtolower(trim($request->email)))->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'بيانات الدخول غير صحيحة',
                'errors'  => [],
            ], 401);
        }

        if (!$this->checkAndSyncAdminRole($user)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بالدخول إلى لوحة تحكم الإدارة',
                'errors'  => [],
            ], 403);
        }

        if ($user->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'حساب الإدارة هذا موقوف حالياً',
                'errors'  => [],
            ], 403);
        }

        $token = $user->createToken('Admin_Access_Token')->accessToken;
        $loadedUser = $user->load('roles', 'permissions');

        return response()->json([
            'success'      => true,
            'message'      => 'تم تسجيل دخول المشرف بنجاح',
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

    public function me(Request $request)
    {
        $user = $request->user();
        if (!$user || !$this->checkAndSyncAdminRole($user)) {
            return response()->json(['success' => false, 'message' => 'غير مصرح', 'errors' => []], 403);
        }

        $loadedUser = $user->load('roles', 'permissions');

        return response()->json([
            'success' => true,
            'message' => 'تم جلب بيانات المشرف بنجاح',
            'user'    => $loadedUser,
            'data'    => $loadedUser,
        ], 200);
    }

    public function logout(Request $request)
    {
        if ($request->user() && $request->user()->token()) {
            $request->user()->token()->revoke();
        }

        return response()->json([
            'success' => true,
            'message' => 'تم تسجيل خروج المشرف بنجاح',
            'data'    => [],
        ], 200);
    }
}
