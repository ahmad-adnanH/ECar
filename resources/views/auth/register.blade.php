<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إنشاء حساب وتأكيد البريد - منصة ECar</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700;800;900&display=swap" rel="stylesheet">
    <style>body { font-family: 'Cairo', sans-serif; }</style>
</head>
<body class="bg-slate-950 text-slate-100 min-h-screen flex items-center justify-center p-4">

    <div class="w-full max-w-lg bg-slate-900 border border-slate-800 rounded-2xl p-6 shadow-2xl space-y-5">
        <div class="flex items-center gap-3 border-b border-slate-800 pb-4">
            <div class="w-10 h-10 rounded-xl bg-emerald-500 text-slate-950 font-black text-xl flex items-center justify-center shadow-lg shadow-emerald-500/20">⚡</div>
            <div>
                <h1 class="font-extrabold text-base text-white">تسجيل حساب جديد وتأكيد البريد (OTP)</h1>
                <p class="text-[11px] text-slate-400">لن يتم إنشاء الحساب حتى تصلك رسالة الرمز وتؤكد ملكية بريدك الإلكتروني</p>
            </div>
        </div>

        @if(session('success'))
            <div class="bg-emerald-950/90 border-r-4 border-emerald-500 text-emerald-200 p-3 rounded-xl text-xs font-bold">✅ {{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="bg-rose-950/90 border-r-4 border-rose-500 text-rose-200 p-3 rounded-xl text-xs font-bold">⚠️ {{ session('error') }}</div>
        @endif
        @if($errors->any())
            <div class="bg-rose-950/90 border-r-4 border-rose-500 text-rose-200 p-3 rounded-xl text-xs space-y-1">
                @foreach($errors->all() as $err) <div>• {{ $err }}</div> @endforeach
            </div>
        @endif

        <!-- الخطوة 1: إدخال البيانات وإرسال رمز التحقق للبريد -->
        <form method="POST" action="{{ route('register.otp.send') }}" class="space-y-3 text-xs">
            @csrf
            <div class="font-bold text-cyan-400 border-b border-slate-800 pb-1">الخطوة 1: أدخل بياناتك لاستلام رمز التحقق</div>

            <div class="grid grid-cols-2 gap-2">
                <div>
                    <label class="block text-slate-300 mb-1 font-semibold">الاسم الكامل</label>
                    <input type="text" name="full_name" value="{{ old('full_name') }}" required placeholder="أحمد عدنان"
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-white focus:border-emerald-500 outline-none">
                </div>
                <div>
                    <label class="block text-slate-300 mb-1 font-semibold">رقم الهاتف</label>
                    <input type="text" name="phone" value="{{ old('phone') }}" placeholder="+9639..."
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-white focus:border-emerald-500 outline-none">
                </div>
            </div>

            <div>
                <label class="block text-slate-300 mb-1 font-semibold">البريد الإلكتروني الحقيقي</label>
                <input type="email" name="email" value="{{ session('pending_email', old('email')) }}" required placeholder="user@gmail.com"
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-white focus:border-emerald-500 outline-none">
            </div>

            <div class="grid grid-cols-2 gap-2">
                <div>
                    <label class="block text-slate-300 mb-1 font-semibold">كلمة المرور</label>
                    <input type="password" name="password" required placeholder="********"
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-white focus:border-emerald-500 outline-none">
                </div>
                <div>
                    <label class="block text-slate-300 mb-1 font-semibold">تأكيد كلمة المرور</label>
                    <input type="password" name="password_confirmation" required placeholder="********"
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-white focus:border-emerald-500 outline-none">
                </div>
            </div>

            <button type="submit" class="w-full bg-cyan-500 hover:bg-cyan-400 text-slate-950 font-black py-2.5 rounded-xl transition">
                إرسال رمز التحقق إلى البريد الإلكتروني ✉️
            </button>
        </form>

        <!-- الخطوة 2: إدخال الرمز المكون من 6 أرقام لإنشاء الحساب -->
        <form method="POST" action="{{ route('register.otp.verify') }}" class="space-y-3 text-xs pt-4 border-t border-slate-800">
            @csrf
            <div class="font-bold text-emerald-400 border-b border-slate-800 pb-1">الخطوة 2: أدخل الرمز المرسل لبريدك لإتمام إنشاء الحساب</div>

            <div>
                <label class="block text-slate-300 mb-1 font-semibold">البريد الإلكتروني المراد تأكيده</label>
                <input type="email" name="email" value="{{ session('pending_email', old('email')) }}" required readonly
                    class="w-full bg-slate-950/60 border border-slate-800 rounded-xl px-3.5 py-2 text-slate-300 outline-none">
            </div>

            <div>
                <label class="block text-slate-300 mb-1 font-semibold">رمز التحقق (6 أرقام)</label>
                <input type="text" name="otp_code" maxlength="6" required placeholder="123456"
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-center tracking-[6px] font-mono text-base text-emerald-400 font-bold focus:border-emerald-500 outline-none">
            </div>

            <button type="submit" class="w-full bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black py-3 rounded-xl transition shadow-lg shadow-emerald-500/15">
                تأكيد الرمز وإنشاء الحساب الآن ✓
            </button>
        </form>

        <div class="text-center pt-2">
            <a href="{{ route('login') }}" class="text-xs text-slate-400 hover:text-emerald-400 font-semibold">← لديك حساب بالفعل؟ سجل الدخول هنا</a>
        </div>
    </div>

</body>
</html>
