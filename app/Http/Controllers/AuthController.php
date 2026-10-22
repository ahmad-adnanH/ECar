<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    // دالة تسجيل حساب جديد
    public function register(Request $request)
    {
        $validatedData = $request->validate([
            'full_name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:6',
            'phone' => 'required|string',
        ]);

        // إنشاء المستخدم
        $user = User::create([
            'full_name' => $validatedData['full_name'],
            'email' => $validatedData['email'],
            'password' => Hash::make($validatedData['password']),
            'phone' => $validatedData['phone'],
            'status' => 'active',
        ]);

        // إنشاء محفظة فارغة للمستخدم الجديد فوراً
        $user->wallet()->create(['balance' => 0]);

        // إصدار التوكن
        $token = $user->createToken('EV_Charging_Token')->accessToken;

        return response()->json([
            'success' => true,
            'message' => 'تم إنشاء الحساب بنجاح',
            'user' => $user,
            'token' => $token
        ], 201);
    }

    // دالة تسجيل الدخول
    public function login(Request $request)
    {
        $loginData = $request->validate([
            'email' => 'required|email',
            'password' => 'required'
        ]);

        if (!Auth::attempt($loginData)) {
            return response()->json(['message' => 'بيانات الدخول غير صحيحة'], 401);
        }

  /** @var \App\Models\User $user */
        $user = Auth::user();
        $token = $user->createToken('EV_Charging_Token')->accessToken;

        return response()->json([
            'success' => true,
            'user' => $user,
            'token' => $token
        ]);
    }
}
