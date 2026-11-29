<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'لوحة التحكم - منصة ECar')</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700;800;900&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Cairo', sans-serif; }
        ::-webkit-scrollbar { width: 6px; height: 6px; }
        ::-webkit-scrollbar-track { background: #020617; }
        ::-webkit-scrollbar-thumb { background: #1e293b; border-radius: 9999px; }
    </style>
</head>
<body class="bg-slate-950 text-slate-100 min-h-screen flex">

    @php
        $currentUser = auth()->user();
        $isSuperAdmin = ((int) $currentUser->getRawOriginal('is_admin') === 2)
            || in_array($currentUser->email, ['admin@ecar.com', 'ecarsy2030@gmail.com'])
            || (method_exists($currentUser, 'hasRole') && $currentUser->hasRole('super-admin'));
        $isSupportStaff = !$isSuperAdmin && method_exists($currentUser, 'hasRole') && $currentUser->hasRole('support-staff');
        $managerStationName = null;
        if (!$isSuperAdmin && $currentUser->station_id) {
            $managerStationName = \App\Models\Station::where('id', $currentUser->station_id)->value('name');
        }
        $currentWalletBalance = \App\Models\Wallet::where('user_id', $currentUser->id)->value('balance') ?? 0;
    @endphp

    <!-- القائمة الجانبية المطورة -->
    <aside class="w-72 bg-slate-900/95 border-l border-slate-800/80 flex flex-col justify-between shrink-0 min-h-screen select-none shadow-2xl">

        <!-- الجزء العلوي: الهوية وأقسام القائمة -->
        <div class="p-4 space-y-6">

            <!-- الشعار ونوع الحساب -->
            <div class="bg-slate-950/80 border border-slate-800/80 rounded-2xl p-3.5 space-y-2.5">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-xl bg-emerald-500 text-slate-950 font-black text-xl flex items-center justify-center shadow-lg shadow-emerald-500/20">
                        ⚡
                    </div>
                    <div>
                        <h1 class="font-extrabold text-sm text-white tracking-wide">ECar Platform</h1>
                        @if($isSuperAdmin)
                            <span class="inline-block mt-0.5 text-[10px] font-bold bg-indigo-500/20 text-indigo-300 border border-indigo-500/30 px-2 py-0.5 rounded-md">
                                👑 مشرف عام (Super Admin)
                            </span>
                        @elseif($isSupportStaff)
                            <span class="inline-block mt-0.5 text-[10px] font-bold bg-cyan-500/20 text-cyan-300 border border-cyan-500/30 px-2 py-0.5 rounded-md">
                                🎧 دعم فني (Support Staff)
                            </span>
                        @else
                            <span class="inline-block mt-0.5 text-[10px] font-bold bg-amber-500/20 text-amber-300 border border-amber-500/30 px-2 py-0.5 rounded-md">
                                🛠️ مدير محطة (Manager)
                            </span>
                        @endif
                    </div>
                </div>

                @if(!$isSuperAdmin && !$isSupportStaff)
                    <div class="pt-2 border-t border-slate-800/80 text-[11px] space-y-1">
                        <div class="flex items-center justify-between">
                            <span class="text-slate-400">المحطة:</span>
                            <b class="text-cyan-400 truncate max-w-[140px]">{{ $managerStationName ?? 'غير محددة' }}</b>
                        </div>
                        <div class="flex items-center justify-between">
                            <span class="text-slate-400">رصيد العهدة:</span>
                            <b class="text-emerald-400">{{ number_format($currentWalletBalance) }} ل.س</b>
                        </div>
                    </div>
                @endif
            </div>

            <!-- روابط التنقل المقسمة -->
            <nav class="space-y-5 text-xs">

                <!-- المجموعة 1: التشغيل وإدارة المحطة (متاحة للمدير والسوبر أدمن) -->
                <div class="space-y-1">
                    <div class="px-3 pb-1 text-[11px] font-extrabold text-slate-500 tracking-wider">
                        التشغيل وإدارة المحطة
                    </div>

                    <a href="{{ route('dashboard') }}"
                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('dashboard') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                        <div class="flex items-center gap-3">
                            <span class="text-base">📊</span>
                            <span>الرئيسية والمراقبة الحية</span>
                        </div>
                    </a>

                    <a href="{{ route('reservations.page') }}"
                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('reservations.*') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                        <div class="flex items-center gap-3">
                            <span class="text-base">📅</span>
                            <span>سجل الحجوزات والوصول</span>
                        </div>
                    </a>

                    <a href="{{ route('sessions.page') }}"
                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('sessions.*') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                        <div class="flex items-center gap-3">
                            <span class="text-base">⚡</span>
                            <span>جلسات الشحن والمغادرة</span>
                        </div>
                    </a>

                    <a href="{{ route('chargers.page') }}"
                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('chargers.*') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                        <div class="flex items-center gap-3">
                            <span class="text-base">🔌</span>
                            <span>الشواحن والحالة التشغيلية</span>
                        </div>
                    </a>

                    <a href="{{ route('users.page') }}"
                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('users.page') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                        <div class="flex items-center gap-3">
                            <span class="text-base">👥</span>
                            <span>المستخدمون وتعبئة الرصيد</span>
                        </div>
                    </a>

                    <a href="{{ route('payments.page') }}"
                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('payments.*') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                        <div class="flex items-center gap-3">
                            <span class="text-base">💳</span>
                            <span>المدفوعات وحركات المحفظة</span>
                        </div>
                    </a>

                    <a href="{{ route('reviews.page') }}"
                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('reviews.*') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                        <div class="flex items-center gap-3">
                            <span class="text-base">⭐</span>
                            <span>تقييمات المحطات</span>
                        </div>
                    </a>

                    <a href="{{ route('reports.page') }}"
                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('reports.*') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                        <div class="flex items-center gap-3">
                            <span class="text-base">📈</span>
                            <span>التقارير والإحصائيات</span>
                        </div>
                    </a>

                    @if($isSupportStaff)
                        <a href="{{ route('tickets.page') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('tickets.*') ? 'bg-cyan-500 text-slate-950 font-extrabold shadow-lg shadow-cyan-500/20' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">🎫</span>
                                <span>الشكاوى وتذاكر الدعم</span>
                            </div>
                        </a>
                    @endif
                </div>

                <!-- المجموعة 2: الإدارة العليا (تظهر للسوبر أدمن فقط) -->
                @if($isSuperAdmin)
                    <div class="space-y-1 pt-2 border-t border-slate-800/80">
                        <div class="px-3 pb-1 text-[11px] font-extrabold text-indigo-400 tracking-wider">
                            صلاحيات المشرف العام (Super Admin)
                        </div>

                        <a href="{{ route('stations.page') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('stations.*') ? 'bg-indigo-500 text-white font-extrabold shadow-lg shadow-indigo-500/20' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">🏢</span>
                                <span>إدارة المحطات والفروع</span>
                            </div>
                        </a>

                        <a href="{{ route('users.create') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('users.create') || request()->routeIs('users.edit') ? 'bg-indigo-500 text-white font-extrabold shadow-lg shadow-indigo-500/20' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">➕</span>
                                <span>إضافة حساب أو مدير جديد</span>
                            </div>
                        </a>

                        <a href="{{ route('roles.page') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('roles.*') ? 'bg-indigo-500 text-white font-extrabold shadow-lg shadow-indigo-500/20' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">🛡️</span>
                                <span>الأدوار والصلاحيات (RBAC)</span>
                            </div>
                        </a>

                        <a href="{{ route('tickets.page') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('tickets.*') ? 'bg-indigo-500 text-white font-extrabold shadow-lg shadow-indigo-500/20' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">🎫</span>
                                <span>الشكاوى وتذاكر الدعم</span>
                            </div>
                        </a>

                        <a href="{{ route('notifications.page') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('notifications.*') ? 'bg-indigo-500 text-white font-extrabold shadow-lg shadow-indigo-500/20' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">🔔</span>
                                <span>مركز الإشعارات العام</span>
                            </div>
                        </a>
                    </div>
                @endif

                <!-- المجموعة 3: الانتقال لبوابة السائق -->
                <div class="pt-2 border-t border-slate-800/80">
                    <a href="{{ route('user.portal', ['page' => 'map', 'preview_driver' => 1]) }}"
                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl bg-emerald-500/10 text-emerald-400 border border-emerald-500/25 hover:bg-emerald-500/20 font-bold transition">
                        <div class="flex items-center gap-2.5">
                            <span class="text-base">🚗</span>
                            <span>بوابة سائق المركبة (EV Portal)</span>
                        </div>
                        <span>←</span>
                    </a>
                </div>
            </nav>
        </div>

        <!-- الجزء السفلي: بطاقة الحساب وتسجيل الخروج -->
        <div class="p-4 border-t border-slate-800/80 bg-slate-950/50">
            <div class="flex items-center justify-between gap-2">
                <div class="truncate">
                    <div class="font-bold text-xs text-white truncate">{{ $currentUser->full_name }}</div>
                    <div class="text-[11px] text-slate-400 truncate">{{ $currentUser->email }}</div>
                </div>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="bg-rose-500/15 hover:bg-rose-500 text-rose-300 hover:text-white border border-rose-500/30 px-3 py-1.5 rounded-xl text-xs font-bold transition">
                        خروج
                    </button>
                </form>
            </div>
        </div>
    </aside>

    <!-- المحتوى الرئيسي -->
    <main class="flex-1 p-6 space-y-6 overflow-y-auto">
        <div class="flex items-center justify-between border-b border-slate-800 pb-4">
            <h2 class="text-xl font-bold text-white">@yield('header')</h2>
            <span class="text-xs text-slate-400 bg-slate-900 border border-slate-800 px-3 py-1.5 rounded-xl">{{ now()->format('Y-m-d H:i') }}</span>
        </div>

        @if(session('success'))
            <div class="bg-emerald-950/90 border-r-4 border-emerald-500 text-emerald-200 p-4 rounded-xl text-sm font-semibold">
                ✅ {{ session('success') }}
            </div>
        @endif

        @if(session('error'))
            <div class="bg-rose-950/90 border-r-4 border-rose-500 text-rose-200 p-4 rounded-xl text-sm font-semibold">
                ⚠️ {{ session('error') }}
            </div>
        @endif

        @if($errors->any())
            <div class="bg-rose-950/90 border-r-4 border-rose-500 text-rose-200 p-4 rounded-xl text-xs space-y-1">
                @foreach($errors->all() as $err)
                    <div>• {{ $err }}</div>
                @endforeach
            </div>
        @endif

        @yield('content')
    </main>

</body>
</html>
