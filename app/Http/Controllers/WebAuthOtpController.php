<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Wallet;
use App\Services\FCMService;
use App\Traits\PortalHelpers;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class WebAuthOtpController extends Controller
{
    use PortalHelpers;

    public function showForgotForm()
    {
        return view('auth.forgot-password');
    }

    public function sendResetOtpCode(Request $request)
    {
        $request->validate(['email' => 'required|email|exists:users,email'], [
            'email.exists' => 'البريد الإلكتروني المدخل غير مسجل في النظام.'
        ]);

        $otpCode = (string) random_int(100000, 999999);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $request->email],
            ['token' => $otpCode, 'created_at' => now()]
        );

        $user = User::where('email', $request->email)->first();

        FCMService::sendAndSave(
            $user->id,
            '🔐 رمز استعادة كلمة المرور',
            "رمز التحقق الخاص بك لإعادة تعيين كلمة المرور هو: <b style='font-size:20px; color:#34d399; letter-spacing:3px;'>{$otpCode}</b> (صالح لمدة 15 دقيقة).",
            'PasswordReset',
            true
        );

        return back()->with('otp_sent_email', $request->email)
                     ->with('success', 'تم إرسال رمز التحقق المكون من 6 أرقام إلى بريدك الإلكتروني وهاتفك.');
    }

    public function resetPasswordWithOtp(Request $request)
    {
        $request->validate([
            'email'    => 'required|email|exists:users,email',
            'otp_code' => 'required|string|size:6',
            'password' => 'required|string|min:6|confirmed',
        ]);

        $record = DB::table('password_reset_tokens')
            ->where('email', $request->email)
            ->where('token', $request->otp_code)
            ->first();

        if (!$record || Carbon::parse($record->created_at)->addMinutes(15)->isPast()) {
            return back()->withInput()->with('otp_sent_email', $request->email)
                         ->with('error', 'رمز التحقق غير صحيح أو منتهي الصلاحية.');
        }

        $user = User::where('email', $request->email)->first();
        $user->update(['password' => Hash::make($request->password)]);

        DB::table('password_reset_tokens')->where('email', $request->email)->delete();

        FCMService::sendAndSave(
            $user->id,
            '✅ تم تغيير كلمة المرور بنجاح',
            'تم تحديث كلمة المرور لحسابك في منصة ECar بنجاح.',
            'SecurityAlert',
            true
        );

        return redirect()->route('login')->with('success', 'تم تغيير كلمة المرور بنجاح! يمكنك تسجيل الدخول الآن.');
    }

    public function showRegisterOtpForm()
    {
        return view('auth.register');
    }

    public function sendRegisterOtp(Request $request)
    {
        $request->merge([
            'email' => strtolower(trim((string) $request->email)),
        ]);

        $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email:filter',
                'max:255',
                'unique:users,email',
                function ($attribute, $value, $fail) {
                    $domain = substr(strrchr($value, "@"), 1);
                    $trustedDomains = ['gmail.com', 'googlemail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'icloud.com', 'live.com'];

                    if (!in_array($domain, $trustedDomains, true) && !@checkdnsrr($domain, 'MX')) {
                        $fail('نطاق البريد الإلكتروني (@' . $domain . ') غير صالح أو غير موجود.');
                    }
                },
            ],
            'phone'    => 'nullable|string|unique:users,phone',
            'password' => 'required|string|min:6|confirmed',
        ], [
            'email.email'        => 'يرجى إدخال عنوان بريد إلكتروني بصيغة صحيحة.',
            'email.unique'       => 'هذا البريد الإلكتروني مسجل مسبقاً في المنصة.',
            'phone.unique'       => 'رقم الهاتف المدخل مسجل مسبقاً.',
            'password.min'       => 'يجب أن تتكون كلمة المرور من 6 محارف على الأقل.',
            'password.confirmed' => 'كلمة المرور وتأكيدها غير متطابقين.',
        ]);

        $otpCode = (string) random_int(100000, 999999);

        session([
            'pending_reg_data' => [
                'full_name'  => $request->full_name,
                'email'      => $request->email,
                'phone'      => $request->phone,
                'password'   => Hash::make($request->password),
                'otp'        => $otpCode,
                'expires_at' => now()->addMinutes(15),
            ]
        ]);

        try {
            $htmlContent = "<!DOCTYPE html>
            <html lang='ar' dir='rtl'>
            <head><meta charset='UTF-8'></head>
            <body style='margin:0; padding:20px; background-color:#f8fafc; font-family:Tahoma, Arial, sans-serif;'>
                <div dir='rtl' style='background:#0f172a; color:#f8fafc; padding:24px; border-radius:16px; max-width:520px; margin:auto; border:1px solid #1e293b;'>
                    <div style='border-bottom:1px solid #1e293b; padding-bottom:12px; margin-bottom:16px;'>
                        <span style='background:#0284c7; color:#ffffff; padding:4px 10px; border-radius:8px; font-weight:bold; font-size:12px;'>منصة ECar Syria</span>
                        <h2 style='color:#ffffff; margin:12px 0 4px 0; font-size:18px;'>🔐 التحقق من ملكية البريد الإلكتروني</h2>
                    </div>
                    <p style='color:#cbd5e1; font-size:14px; line-height:1.7;'>مرحباً <b>{$request->full_name}</b>،</p>
                    <p style='color:#cbd5e1; font-size:14px; line-height:1.7;'>رمز التحقق الخاص بك لإتمام إنشاء الحساب في منصة ECar هو:</p>
                    <div style='background:#020617; border:2px dashed #10b981; padding:16px; text-align:center; border-radius:12px; margin:20px 0;'>
                        <span style='font-size:28px; color:#34d399; font-weight:900; letter-spacing:6px;'>{$otpCode}</span>
                    </div>
                    <p style='color:#94a3b8; font-size:12px;'>هذا الرمز صالح لمدة 15 دقيقة.</p>
                </div>
            </body>
            </html>";

            Mail::html($htmlContent, function ($message) use ($request) {
                $message->to($request->email, $request->full_name)
                        ->replyTo(config('mail.from.address'), config('mail.from.name'))
                        ->subject("منصة ECar - رمز التحقق لتأكيد ملكية الحساب");
            });
        } catch (\Throwable $e) {
            Log::error('Register OTP Email Error: ' . $e->getMessage());
            return back()->withInput()->with('error', 'تعذر إرسال رمز التحقق إلى هذا البريد الإلكتروني.');
        }

        return back()->withInput()
                     ->with('pending_email', $request->email)
                     ->with('success', 'تم إرسال رمز التحقق (6 أرقام) إلى بريدك الإلكتروني! أدخله بالأسفل لإتمام إنشاء الحساب.');
    }

    public function verifyAndRegister(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'otp_code' => 'required|string|size:6',
        ], [
            'otp_code.size' => 'رمز التحقق يجب أن يتكون من 6 أرقام بالضبط.',
        ]);

        $pendingData = session('pending_reg_data');

        if (!$pendingData || $pendingData['email'] !== $request->email || $pendingData['otp'] !== $request->otp_code || now()->greaterThan($pendingData['expires_at'])) {
            return back()->withInput()
                         ->with('pending_email', $request->email)
                         ->with('error', 'رمز التحقق غير صحيح أو منتهي الصلاحية.');
        }

        $user = User::create([
            'full_name'         => $pendingData['full_name'],
            'email'             => $pendingData['email'],
            'phone'             => $pendingData['phone'],
            'password'          => $pendingData['password'],
            'status'            => 'active',
            'is_admin'          => 0,
            'email_verified_at' => now(),
        ]);

        $this->syncSpatieRoleForUser($user, 0);
        Wallet::firstOrCreate(['user_id' => $user->id], ['balance' => 0]);
        session()->forget('pending_reg_data');

        auth()->login($user);

        FCMService::sendAndSave(
            $user->id,
            '🎉 تهانينا! تم تفعيل حسابك بنجاح في منصة ECar',
            "أهلاً بك يا <b>{$user->full_name}</b> في منصة ECar Syria لشحن المركبات الكهربائية!<br>تم التحقق من بريدك الإلكتروني وتفعيل حسابك ومحفظتك الإلكترونية بنجاح.",
            'SessionCompleted',
            true
        );

        return redirect()->route('user.portal')->with('success', 'تهانينا! تم التحقق من بريدك الإلكتروني وإنشاء حسابك بنجاح.');
    }
}
