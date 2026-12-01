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

        $userRoles = \Illuminate\Support\Facades\DB::table('model_has_roles')
            ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
            ->where('model_has_roles.model_id', $currentUser->id)
            ->select('roles.id', 'roles.name')
            ->get();

        $userRoleIds   = $userRoles->pluck('id')->toArray();
        $userRoleNames = $userRoles->pluck('name')->toArray();

        $isSuperAdmin = ((int) $currentUser->getRawOriginal('is_admin') === 2)
            || in_array($currentUser->email, ['admin@ecar.com', 'ecarsy2030@gmail.com'], true)
            || in_array('super-admin', $userRoleNames, true);

        $isStationManager = !$isSuperAdmin && (
            in_array('station-manager', $userRoleNames, true)
            || (empty($userRoleNames) && (int) $currentUser->getRawOriginal('is_admin') === 1)
        );

        $isSupportStaff = !$isSuperAdmin && in_array('support-staff', $userRoleNames, true);
        $primaryRoleName = $userRoleNames[0] ?? ($isSuperAdmin ? 'super-admin' : ($isStationManager ? 'station-manager' : 'ev-user'));

        $userPermissions = [];
        if (!$isSuperAdmin) {
            if (!empty($userRoleIds)) {
                $rolePerms = \Illuminate\Support\Facades\DB::table('role_has_permissions')
                    ->join('permissions', 'role_has_permissions.permission_id', '=', 'permissions.id')
                    ->whereIn('role_has_permissions.role_id', $userRoleIds)
                    ->pluck('permissions.name')
                    ->toArray();

                $directPerms = \Illuminate\Support\Facades\DB::table('model_has_permissions')
                    ->join('permissions', 'model_has_permissions.permission_id', '=', 'permissions.id')
                    ->where('model_has_permissions.model_id', $currentUser->id)
                    ->pluck('permissions.name')
                    ->toArray();

                $userPermissions = array_values(array_unique(array_merge($rolePerms, $directPerms)));
            } elseif ((int) $currentUser->getRawOriginal('is_admin') === 1) {
                $userPermissions = [
                    'users.view', 'stations.view', 'chargers.view', 'chargers.create', 'chargers.update',
                    'reservations.view', 'reservations.update', 'sessions.view', 'sessions.create', 'sessions.update',
                    'payments.view', 'payments.create', 'reports.view',
                ];
            }
        }

        $hasPerm = function (string $permission) use ($isSuperAdmin, $userPermissions): bool {
            return $isSuperAdmin || in_array($permission, $userPermissions, true);
        };

        $canManageStations    = $hasPerm('stations.create') || $hasPerm('stations.update') || $hasPerm('stations.delete') || ($hasPerm('stations.view') && !$isStationManager);
        $canCreateUsers       = $hasPerm('users.create');
        $canViewRoles         = $hasPerm('roles.view');
        $canViewTickets       = $hasPerm('tickets.view');
        $canViewNotifications = $isSuperAdmin;

        $showManagementSection = $canManageStations || $canCreateUsers || $canViewRoles || $canViewTickets || $canViewNotifications;

        $managerStationName = null;
        if ($isStationManager && $currentUser->station_id) {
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
                    <div class="min-w-0">
                        <h1 class="font-extrabold text-sm text-white tracking-wide">ECar Platform</h1>
                        @if($isSuperAdmin)
                            <span class="inline-block mt-0.5 text-[10px] font-bold bg-indigo-500/20 text-indigo-300 border border-indigo-500/30 px-2 py-0.5 rounded-md">
                                👑 مشرف عام (Super Admin)
                            </span>
                        @elseif($isSupportStaff)
                            <span class="inline-block mt-0.5 text-[10px] font-bold bg-cyan-500/20 text-cyan-300 border border-cyan-500/30 px-2 py-0.5 rounded-md">
                                🎧 دعم فني (Support Staff)
                            </span>
                        @elseif($isStationManager)
                            <span class="inline-block mt-0.5 text-[10px] font-bold bg-amber-500/20 text-amber-300 border border-amber-500/30 px-2 py-0.5 rounded-md">
                                🛠️ مدير محطة (Manager)
                            </span>
                        @else
                            <span class="inline-block mt-0.5 text-[10px] font-bold bg-purple-500/20 text-purple-300 border border-purple-500/30 px-2 py-0.5 rounded-md truncate max-w-[165px]">
                                🛡️ {{ $primaryRoleName }}
                            </span>
                        @endif
                    </div>
                </div>

                @if($isStationManager)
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

            <!-- روابط التنقل المقسمة حسب الصلاحيات الفعلية -->
            <nav class="space-y-5 text-xs">

                <!-- المجموعة 1: التشغيل والمتابعة -->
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

                    @if($hasPerm('reservations.view'))
                        <a href="{{ route('reservations.page') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('reservations.*') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">📅</span>
                                <span>سجل الحجوزات والوصول</span>
                            </div>
                        </a>
                    @endif

                    @if($hasPerm('sessions.view'))
                        <a href="{{ route('sessions.page') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('sessions.*') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">⚡</span>
                                <span>جلسات الشحن والمغادرة</span>
                            </div>
                        </a>
                    @endif

                    @if($hasPerm('chargers.view'))
                        <a href="{{ route('chargers.page') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('chargers.*') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">🔌</span>
                                <span>الشواحن والحالة التشغيلية</span>
                            </div>
                        </a>
                    @endif

                    @if($hasPerm('users.view'))
                        <a href="{{ route('users.page') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('users.page') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">👥</span>
                                <span>المستخدمون وتعبئة الرصيد</span>
                            </div>
                        </a>
                    @endif

                    @if($hasPerm('payments.view'))
                        <a href="{{ route('payments.page') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('payments.*') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">💳</span>
                                <span>المدفوعات وحركات المحفظة</span>
                            </div>
                        </a>
                    @endif

                    @if($hasPerm('stations.view'))
                        <a href="{{ route('reviews.page') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('reviews.*') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">⭐</span>
                                <span>تقييمات المحطات</span>
                            </div>
                        </a>
                    @endif

                    @if($hasPerm('reports.view'))
                        <a href="{{ route('reports.page') }}"
                           class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('reports.*') ? 'bg-emerald-500 text-slate-950 font-extrabold shadow-lg shadow-emerald-500/15' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                            <div class="flex items-center gap-3">
                                <span class="text-base">📈</span>
                                <span>التقارير والإحصائيات</span>
                            </div>
                        </a>
                    @endif
                </div>

                <!-- المجموعة 2: الإدارة والصلاحيات والدعم (تظهر ديناميكياً حسب الصلاحيات) -->
                @if($showManagementSection)
                    <div class="space-y-1 pt-2 border-t border-slate-800/80">
                        <div class="px-3 pb-1 text-[11px] font-extrabold text-indigo-400 tracking-wider">
                            {{ $isSuperAdmin ? 'صلاحيات المشرف العام (Super Admin)' : 'الإدارة والدعم الفني' }}
                        </div>

                        @if($canManageStations)
                            <a href="{{ route('stations.page') }}"
                               class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('stations.*') ? 'bg-indigo-500 text-white font-extrabold shadow-lg shadow-indigo-500/20' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                                <div class="flex items-center gap-3">
                                    <span class="text-base">🏢</span>
                                    <span>إدارة المحطات والفروع</span>
                                </div>
                            </a>
                        @endif

                        @if($canCreateUsers)
                            <a href="{{ route('users.create') }}"
                               class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('users.create') || request()->routeIs('users.edit') ? 'bg-indigo-500 text-white font-extrabold shadow-lg shadow-indigo-500/20' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                                <div class="flex items-center gap-3">
                                    <span class="text-base">➕</span>
                                    <span>إضافة حساب أو مدير جديد</span>
                                </div>
                            </a>
                        @endif

                        @if($canViewRoles)
                            <a href="{{ route('roles.page') }}"
                               class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('roles.*') ? 'bg-indigo-500 text-white font-extrabold shadow-lg shadow-indigo-500/20' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                                <div class="flex items-center gap-3">
                                    <span class="text-base">🛡️</span>
                                    <span>الأدوار والصلاحيات (RBAC)</span>
                                </div>
                            </a>
                        @endif

                        @if($canViewTickets)
                            <a href="{{ route('tickets.page') }}"
                               class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('tickets.*') ? 'bg-indigo-500 text-white font-extrabold shadow-lg shadow-indigo-500/20' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                                <div class="flex items-center gap-3">
                                    <span class="text-base">🎫</span>
                                    <span>الشكاوى وتذاكر الدعم</span>
                                </div>
                            </a>
                        @endif

                        @if($canViewNotifications)
                            <a href="{{ route('notifications.page') }}"
                               class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition-all {{ request()->routeIs('notifications.*') ? 'bg-indigo-500 text-white font-extrabold shadow-lg shadow-indigo-500/20' : 'text-slate-300 hover:bg-slate-800/70 hover:text-white font-semibold' }}">
                                <div class="flex items-center gap-3">
                                    <span class="text-base">🔔</span>
                                    <span>مركز الإشعارات العام</span>
                                </div>
                            </a>
                        @endif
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
            <span class="text-xs text-slate-400 bg-slate-900 border border-slate-800 px-3 py-1.5 rounded-xl">{{ now('Asia/Damascus')->format('Y-m-d H:i') }}</span>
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
