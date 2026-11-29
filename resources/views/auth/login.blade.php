<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تسجيل الدخول - منصة ECar Syria</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700;800;900&display=swap" rel="stylesheet">
    <style>body { font-family: 'Cairo', sans-serif; }</style>
</head>
<body class="bg-slate-950 text-slate-100 min-h-screen flex items-center justify-center p-4">

    <div class="w-full max-w-md bg-slate-900 border border-slate-800 rounded-2xl p-6 shadow-2xl space-y-5">
        <!-- ترويسة المنصة -->
        <div class="flex items-center gap-3 border-b border-slate-800 pb-4">
            <div class="w-11 h-11 rounded-xl bg-emerald-500 text-slate-950 font-black text-2xl flex items-center justify-center shadow-lg shadow-emerald-500/20">⚡</div>
            <div>
                <h1 class="font-extrabold text-base text-white">تسجيل الدخول - منصة ECar Syria</h1>
                <p class="text-[11px] text-slate-400">بوابة شحن المركبات الكهربائية وإدارة المحطات</p>
            </div>
        </div>

        <!-- رسائل التنبيه والنجاح -->
        @if(session('success'))
            <div class="bg-emerald-950/90 border-r-4 border-emerald-500 text-emerald-200 p-3 rounded-xl text-xs font-bold">
                ✅ {{ session('success') }}
            </div>
        @endif

        @if(session('status'))
            <div class="bg-emerald-950/90 border-r-4 border-emerald-500 text-emerald-200 p-3 rounded-xl text-xs font-bold">
                ✅ {{ session('status') }}
            </div>
        @endif

        @if(session('error'))
            <div class="bg-rose-950/90 border-r-4 border-rose-500 text-rose-200 p-3 rounded-xl text-xs font-bold">
                ⚠️ {{ session('error') }}
            </div>
        @endif

        @if($errors->any())
            <div class="bg-rose-950/90 border-r-4 border-rose-500 text-rose-200 p-3 rounded-xl text-xs space-y-1">
                @foreach($errors->all() as $err)
                    <div>• {{ $err }}</div>
                @endforeach
            </div>
        @endif

        <!-- نموذج تسجيل الدخول -->
        <form method="POST" action="{{ route('login') }}" class="space-y-4 text-xs">
            @csrf

            <div>
                <label class="block text-slate-300 mb-1.5 font-semibold">البريد الإلكتروني</label>
                <input type="email" name="email" value="{{ old('email') }}" required autofocus placeholder="user@gmail.com"
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white focus:border-emerald-500 outline-none transition">
            </div>

            <div>
                <div class="flex items-center justify-between mb-1.5">
                    <label class="text-slate-300 font-semibold">كلمة المرور</label>
                    <a href="{{ Route::has('password.otp.request') ? route('password.otp.request') : url('/forgot-password') }}"
                       class="text-cyan-400 hover:text-cyan-300 font-bold text-[11px] hover:underline">
                        نسيت كلمة المرور؟ (إرسال رمز OTP)
                    </a>
                </div>
                <input type="password" name="password" required placeholder="********"
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white focus:border-emerald-500 outline-none transition">
            </div>

            <div class="flex items-center justify-between pt-1">
                <label class="inline-flex items-center gap-2 cursor-pointer text-slate-400">
                    <input type="checkbox" name="remember" class="rounded bg-slate-950 border-slate-700 text-emerald-500 focus:ring-emerald-500">
                    <span>تذكر دخولي على هذا الجهاز</span>
                </label>
            </div>

            <button type="submit" class="w-full bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black py-3 rounded-xl transition shadow-lg shadow-emerald-500/15 text-sm">
                تسجيل الدخول إلى المنصة ←
            </button>
        </form>

        <!-- قسم إنشاء حساب جديد بالتحقق من البريد -->
        <div class="pt-4 border-t border-slate-800 text-center space-y-2.5">
            <p class="text-xs text-slate-400">ليس لديك حساب في منصة ECar بعد؟</p>
            <a href="{{ Route::has('register.otp.form') ? route('register.otp.form') : url('/register') }}"
               class="block w-full bg-slate-950 hover:bg-slate-800 text-emerald-400 border border-emerald-500/30 font-bold py-2.5 rounded-xl text-xs transition">
                ✨ إنشاء حساب جديد وتأكيد البريد برمز (OTP)
            </a>
        </div>
    </div>

</body>
</html>
