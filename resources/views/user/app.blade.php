<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>بوابة السائق - منصة ECar Syria</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <style>
        body { font-family: 'Cairo', sans-serif; }
        .leaflet-popup-content-wrapper { background: #0f172a; color: #f8fafc; border: 1px solid #1e293b; border-radius: 12px; }
        .leaflet-popup-tip { background: #0f172a; }
    </style>
</head>
<body class="bg-slate-950 text-slate-100 min-h-screen flex flex-col lg:flex-row">

@php
    // تثبيت توقيت دمشق (Asia/Damascus) إجبارياً في كامل بوابة السائق
    date_default_timezone_set('Asia/Damascus');
    \Carbon\Carbon::setLocale('ar');
    $damascusNow = \Carbon\Carbon::now('Asia/Damascus');

    // جلب التسعيرة الديناميكية الحالية (تتحدث تلقائياً عند تعديل المشرف العام)
    $automationService = app(\App\Services\ChargingAutomationService::class);
    $pricingSettings   = $automationService->getPricingSettings();
    $acPriceSyp        = (float) ($pricingSettings->ac_price_syp ?? 2500);
    $dcPriceSyp        = (float) ($pricingSettings->dc_price_syp ?? 4000);
    $overstayFeeSyp    = (float) ($pricingSettings->overstay_fee_syp ?? 0);

    $page = request('page', (request()->has('vehicle_id') || request()->has('station_id')) ? 'booking' : 'map');

    $myNotifications = \App\Models\Notification::where('user_id', $user->id)->latest()->get();
    $unreadCount = \App\Models\Notification::where('user_id', $user->id)->where('is_read', false)->count();
    $myReports = \App\Models\Report::where('user_id', $user->id)->latest()->get();
    $walletTransactions = \App\Models\WalletTransaction::where('wallet_id', $wallet->id)->latest()->get();

    // المحطات المفضلة للمستخدم (FR-094 -> FR-096)
    $favoriteStationIds = [];
    if (\Illuminate\Support\Facades\Schema::hasTable('favorites')) {
        $favoriteStationIds = \Illuminate\Support\Facades\DB::table('favorites')
            ->where('user_id', $user->id)
            ->pluck('station_id')
            ->toArray();
    }
    $favoriteStations = \App\Models\Station::with('chargers')->whereIn('id', $favoriteStationIds)->get();

    // متوسط التقييمات لكل محطة (FR-101)
    $stationRatings = \App\Models\Review::selectRaw('station_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews_count')
        ->groupBy('station_id')
        ->get()
        ->keyBy('station_id');

    // فلترة المحطات في واجهة الخريطة والبحث (FR-043 -> FR-046)
    $filteredStations = $stations->filter(function ($st) {
        if (request()->filled('search_q')) {
            $q = mb_strtolower(trim(request('search_q')));
            if (!str_contains(mb_strtolower($st->name), $q) && !str_contains(mb_strtolower($st->address), $q)) {
                return false;
            }
        }
        if (request()->filled('filter_city') && $st->city !== request('filter_city')) {
            return false;
        }
        if (request()->filled('filter_type')) {
            $hasType = ($st->chargers ?? collect())->contains('type', request('filter_type'));
            if (!$hasType) return false;
        }
        if (request()->boolean('only_available')) {
            $hasAvailable = ($st->chargers ?? collect())->contains('status', 'Available');
            if (!$hasAvailable) return false;
        }
        return true;
    })->values();

    // الشرط الصارم للتقييم (BR-012): المحطات التي زارها المستخدم وأتم فيها جلسة شحن مكتملة فقط
    $visitedStationIds = \Illuminate\Support\Facades\DB::table('reservations')
        ->leftJoin('charging_sessions', 'reservations.id', '=', 'charging_sessions.reservation_id')
        ->where('reservations.user_id', $user->id)
        ->where(function ($q) {
            $q->where('reservations.status', 'Completed')
              ->orWhere('charging_sessions.charging_status', 'Completed');
        })
        ->pluck('reservations.station_id')
        ->unique();

    $visitedStations = \App\Models\Station::whereIn('id', $visitedStationIds)->get();
    $myReviews = \App\Models\Review::with('station')->where('user_id', $user->id)->latest()->get();

    // سجل الشحن والمدفوعات مع الفلترة بالتاريخ (FR-084 & FR-091 -> FR-093)
    $historyQuery = \App\Models\ChargingSession::with(['reservation.station', 'reservation.charger', 'reservation.vehicle', 'payment'])
        ->whereHas('reservation', function ($q) use ($user) {
            $q->where('user_id', $user->id);
        })
        ->orderBy('id', 'desc');

    if (request()->filled('from_date')) {
        $historyQuery->whereDate('created_at', '>=', request('from_date'));
    }
    if (request()->filled('to_date')) {
        $historyQuery->whereDate('created_at', '<=', request('to_date'));
    }
    $chargingHistory = $historyQuery->get();

    // المركبة الافتراضية للحجز السريع (FR-019)
    $defaultVehicle = $vehicles->firstWhere('is_default', true) ?? $vehicles->first();

    // قائمة السيارات العشر المعتمدة في ملف الـ Dataset الرسمي
    $approvedDatasetVehicles = [
        ['manufacturer' => 'Tesla', 'model' => 'Model 3', 'year' => 2025, 'battery' => 75, 'ac' => 11, 'dc' => 250, 'connectors' => 'Type 2, CCS2'],
        ['manufacturer' => 'Tesla', 'model' => 'Model Y', 'year' => 2025, 'battery' => 75, 'ac' => 11, 'dc' => 250, 'connectors' => 'Type 2, CCS2'],
        ['manufacturer' => 'Volkswagen', 'model' => 'ID.4', 'year' => 2025, 'battery' => 77, 'ac' => 11, 'dc' => 135, 'connectors' => 'Type 2, CCS2'],
        ['manufacturer' => 'Hyundai', 'model' => 'Ioniq 5', 'year' => 2025, 'battery' => 84, 'ac' => 11, 'dc' => 235, 'connectors' => 'Type 2, CCS2'],
        ['manufacturer' => 'Kia', 'model' => 'EV6', 'year' => 2025, 'battery' => 84, 'ac' => 11, 'dc' => 240, 'connectors' => 'Type 2, CCS2'],
        ['manufacturer' => 'BMW', 'model' => 'i4', 'year' => 2025, 'battery' => 84, 'ac' => 11, 'dc' => 205, 'connectors' => 'Type 2, CCS2'],
        ['manufacturer' => 'Mercedes-Benz', 'model' => 'EQE', 'year' => 2025, 'battery' => 90, 'ac' => 11, 'dc' => 170, 'connectors' => 'Type 2, CCS2'],
        ['manufacturer' => 'Audi', 'model' => 'Q4 e-tron', 'year' => 2025, 'battery' => 82, 'ac' => 11, 'dc' => 135, 'connectors' => 'Type 2, CCS2'],
        ['manufacturer' => 'Nissan', 'model' => 'Leaf', 'year' => 2024, 'battery' => 40, 'ac' => 6.6, 'dc' => 46, 'connectors' => 'Type 2, CHAdeMO'],
        ['manufacturer' => 'Mitsubishi', 'model' => 'Outlander PHEV', 'year' => 2024, 'battery' => 20, 'ac' => 3.7, 'dc' => 22, 'connectors' => 'Type 2, CHAdeMO'],
    ];

    $pageTitles = [
        'map'           => '🗺️ واجهة خريطة المحطات والبحث المتقدم',
        'favorites'     => '❤️ واجهة محطاتي المفضلة',
        'booking'       => '📅 واجهة حجز موعد شحن ذكي (Energy-Based)',
        'session'       => '⚡ واجهة جلسة الشحن النشطة والدفع',
        'vehicles'      => '🚗 واجهة مركباتي وإدارة المركبات المعتمدة',
        'wallet'        => '💳 واجهة محفظة الحساب وسجل العمليات',
        'reservations'  => '📋 واجهة سجل حجوزاتي',
        'history'       => '📜 واجهة سجل الشحن والمدفوعات السابقة',
        'reviews'       => '⭐ واجهة تقييم المحطات التي زرتها',
        'profile'       => '👤 واجهة تعديل معلومات الحساب الشخصي',
        'support'       => '🛠️ واجهة الدعم الفني والشكاوى',
        'notifications' => '🔔 واجهة الإشعارات والتنبيهات',
    ];
@endphp

<!-- القائمة الجانبية الثابتة (Sidebar) -->
<aside class="w-full lg:w-72 bg-slate-900 border-b lg:border-b-0 lg:border-l border-slate-800 flex flex-col justify-between p-5 lg:min-h-screen shrink-0 shadow-2xl">
    <div class="space-y-4">
        <div class="flex items-center gap-3 border-b border-slate-800 pb-4">
            <div class="w-11 h-11 rounded-2xl bg-emerald-500 text-slate-950 font-black text-2xl flex items-center justify-center shadow-lg shadow-emerald-500/20">⚡</div>
            <div>
                <h1 class="font-black text-base text-white">ECar Syria</h1>
                <p class="text-[11px] text-slate-400">بوابة السائق الكهربائي</p>
            </div>
        </div>

        <div class="bg-slate-950 border border-slate-800 rounded-2xl p-3.5 space-y-2 text-xs">
            <div class="font-extrabold text-white text-sm truncate">{{ $user->full_name }}</div>
            <div class="text-[11px] text-slate-400 truncate">{{ $user->email }}</div>
            <div class="pt-2 border-t border-slate-800 flex items-center justify-between">
                <span class="text-slate-400">رصيد المحفظة:</span>
                <b class="text-emerald-400 font-black">{{ number_format($wallet->balance) }} ل.س</b>
            </div>
            <div class="flex items-center justify-between">
                <span class="text-slate-400">عداد الغياب:</span>
                <b class="{{ $user->no_show_count >= 3 ? 'text-rose-400' : 'text-amber-400' }}">{{ $user->no_show_count }}/3</b>
            </div>
        </div>

        <!-- روابط الواجهات المستقلة -->
        <nav class="space-y-1 text-xs font-bold">
            <a href="{{ route('user.portal', ['page' => 'map']) }}"
               class="flex items-center justify-between px-3.5 py-2 rounded-xl transition {{ $page === 'map' ? 'bg-emerald-500 text-slate-950 font-black' : 'text-slate-300 hover:bg-slate-800' }}">
                <span>🗺️ الخريطة والبحث عن محطة</span>
            </a>

            <a href="{{ route('user.portal', ['page' => 'favorites']) }}"
               class="flex items-center justify-between px-3.5 py-2 rounded-xl transition {{ $page === 'favorites' ? 'bg-emerald-500 text-slate-950 font-black' : 'text-slate-300 hover:bg-slate-800' }}">
                <span>❤️ المحطات المفضلة</span>
                <span class="bg-rose-500/20 text-rose-300 text-[10px] px-2 py-0.5 rounded-full">{{ count($favoriteStationIds) }}</span>
            </a>

            <a href="{{ route('user.portal', ['page' => 'booking']) }}"
               class="flex items-center justify-between px-3.5 py-2 rounded-xl transition {{ $page === 'booking' ? 'bg-emerald-500 text-slate-950 font-black' : 'text-slate-300 hover:bg-slate-800' }}">
                <span>📅 حجز موعد شحن</span>
            </a>

            <a href="{{ route('user.portal', ['page' => 'session']) }}"
               class="flex items-center justify-between px-3.5 py-2 rounded-xl transition {{ $page === 'session' ? 'bg-emerald-500 text-slate-950 font-black' : 'text-slate-300 hover:bg-slate-800' }}">
                <span>⚡ الجلسة النشطة والدفع</span>
                @if($activeSession)
                    <span class="bg-rose-500 text-white text-[10px] font-black px-2 py-0.5 rounded-full animate-pulse">نشطة</span>
                @endif
            </a>

            <a href="{{ route('user.portal', ['page' => 'vehicles']) }}"
               class="flex items-center justify-between px-3.5 py-2 rounded-xl transition {{ $page === 'vehicles' ? 'bg-emerald-500 text-slate-950 font-black' : 'text-slate-300 hover:bg-slate-800' }}">
                <span>🚗 مركباتي وإضافة مركبة</span>
                <span class="bg-slate-800 text-slate-200 text-[10px] px-2 py-0.5 rounded-full">{{ $vehicles->count() }}</span>
            </a>

            <a href="{{ route('user.portal', ['page' => 'wallet']) }}"
               class="flex items-center justify-between px-3.5 py-2 rounded-xl transition {{ $page === 'wallet' ? 'bg-emerald-500 text-slate-950 font-black' : 'text-slate-300 hover:bg-slate-800' }}">
                <span>💳 المحفظة وسجل العمليات</span>
            </a>

            <a href="{{ route('user.portal', ['page' => 'reservations']) }}"
               class="flex items-center justify-between px-3.5 py-2 rounded-xl transition {{ $page === 'reservations' ? 'bg-emerald-500 text-slate-950 font-black' : 'text-slate-300 hover:bg-slate-800' }}">
                <span>📋 سجل حجوزاتي</span>
            </a>

            <a href="{{ route('user.portal', ['page' => 'history']) }}"
               class="flex items-center justify-between px-3.5 py-2 rounded-xl transition {{ $page === 'history' ? 'bg-emerald-500 text-slate-950 font-black' : 'text-slate-300 hover:bg-slate-800' }}">
                <span>📜 سجل الشحن والمدفوعات</span>
            </a>

            <a href="{{ route('user.portal', ['page' => 'reviews']) }}"
               class="flex items-center justify-between px-3.5 py-2 rounded-xl transition {{ $page === 'reviews' ? 'bg-emerald-500 text-slate-950 font-black' : 'text-slate-300 hover:bg-slate-800' }}">
                <span>⭐ تقييم المحطات المزورة</span>
                <span class="bg-amber-500/20 text-amber-300 text-[10px] px-2 py-0.5 rounded-full">{{ $visitedStations->count() }}</span>
            </a>

            <a href="{{ route('user.portal', ['page' => 'profile']) }}"
               class="flex items-center justify-between px-3.5 py-2 rounded-xl transition {{ $page === 'profile' ? 'bg-emerald-500 text-slate-950 font-black' : 'text-slate-300 hover:bg-slate-800' }}">
                <span>👤 تعديل معلومات الحساب</span>
            </a>

            <a href="{{ route('user.portal', ['page' => 'support']) }}"
               class="flex items-center justify-between px-3.5 py-2 rounded-xl transition {{ $page === 'support' ? 'bg-emerald-500 text-slate-950 font-black' : 'text-slate-300 hover:bg-slate-800' }}">
                <span>🛠️ الدعم الفني والشكاوى</span>
            </a>

            <a href="{{ route('user.portal', ['page' => 'notifications']) }}"
               class="flex items-center justify-between px-3.5 py-2 rounded-xl transition {{ $page === 'notifications' ? 'bg-emerald-500 text-slate-950 font-black' : 'text-slate-300 hover:bg-slate-800' }}">
                <span>🔔 الإشعارات والتنبيهات</span>
                @if($unreadCount > 0)
                    <span class="bg-rose-600 text-white text-[10px] font-black px-2 py-0.5 rounded-full">{{ $unreadCount }}</span>
                @endif
            </a>
        </nav>
    </div>

    <div class="space-y-2 pt-4 border-t border-slate-800 text-xs mt-4">
        @if((int) $user->getRawOriginal('is_admin') >= 1 || in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com']))
            <a href="{{ route('dashboard') }}" class="block w-full text-center bg-cyan-500 hover:bg-cyan-400 text-slate-950 font-black py-2.5 rounded-xl transition">
                ⚙️ لوحة الإدارة
            </a>
        @endif
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="w-full bg-rose-600/20 hover:bg-rose-600 text-rose-300 hover:text-white border border-rose-500/30 font-bold py-2.5 rounded-xl transition">
                تسجيل الخروج
            </button>
        </form>
    </div>
</aside>

<!-- منطقة عرض الواجهة المستقلة المختارة فقط -->
<main class="flex-1 p-4 md:p-8 max-w-5xl mx-auto w-full space-y-6">

    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-4 flex flex-wrap items-center justify-between gap-2 shadow-lg">
        <h2 class="font-black text-base md:text-lg text-white">{{ $pageTitles[$page] ?? 'بوابة السائق' }}</h2>
        <div class="flex items-center gap-3 text-xs">
            <span class="text-emerald-400 bg-slate-950 border border-slate-800 px-3 py-1 rounded-xl font-bold">
                🕒 توقيت دمشق: {{ $damascusNow->format('Y-m-d H:i') }}
            </span>
            <span class="text-slate-400">مرحباً، {{ $user->full_name }}</span>
        </div>
    </div>

    @if(session('success'))
        <div class="bg-emerald-950/90 border-r-4 border-emerald-500 text-emerald-200 p-4 rounded-xl text-xs md:text-sm font-bold shadow-lg">
            ✅ {{ session('success') }}
        </div>
    @endif
    @if(session('error'))
        <div class="bg-rose-950/90 border-r-4 border-rose-500 text-rose-200 p-4 rounded-xl text-xs md:text-sm font-bold shadow-lg">
            ⚠️ {{ session('error') }}
        </div>
    @endif
    @if($errors->any())
        <div class="bg-rose-950/90 border-r-4 border-rose-500 text-rose-200 p-4 rounded-xl text-xs space-y-1 shadow-lg">
            @foreach($errors->all() as $err)
                <div>• {{ $err }}</div>
            @endforeach
        </div>
    @endif

    @if($page === 'map')
        <!-- 1. واجهة الخريطة والبحث والفلترة عن المحطات (FR-043 -> FR-051) -->
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-4 shadow-xl">
            <form method="GET" action="{{ route('user.portal') }}" class="grid grid-cols-1 md:grid-cols-5 gap-2.5 text-xs">
                <input type="hidden" name="page" value="map">
                <input type="text" name="search_q" value="{{ request('search_q') }}" placeholder="🔍 ابحث باسم المحطة أو العنوان..."
                    class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5 text-white outline-none">

                <select name="filter_city" class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5 text-white outline-none">
                    <option value="">كل المدن</option>
                    @foreach($stations->pluck('city')->unique() as $city)
                        <option value="{{ $city }}" {{ request('filter_city') == $city ? 'selected' : '' }}>{{ $city }}</option>
                    @endforeach
                </select>

                <select name="filter_type" class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5 text-white outline-none">
                    <option value="">كل أنواع الشحن (AC / DC)</option>
                    <option value="AC" {{ request('filter_type') == 'AC' ? 'selected' : '' }}>AC ({{ number_format($acPriceSyp) }} ل.س/kWh)</option>
                    <option value="DC" {{ request('filter_type') == 'DC' ? 'selected' : '' }}>DC سريع ({{ number_format($dcPriceSyp) }} ل.س/kWh)</option>
                </select>

                <label class="flex items-center gap-2 bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5 text-slate-300 cursor-pointer">
                    <input type="checkbox" name="only_available" value="1" {{ request()->boolean('only_available') ? 'checked' : '' }}>
                    <span>متاح الآن فقط</span>
                </label>

                <button type="submit" class="bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black rounded-xl py-2.5 transition">
                    تطبيق الفلترة
                </button>
            </form>

            <div id="stationsMap" class="w-full h-[420px] rounded-2xl border border-slate-800 z-0"></div>

            <!-- بطاقات تفاصيل المحطات مع متوسط التقييم والمفضلة -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 pt-2">
                @foreach($filteredStations as $st)
                    @php
                        $availCount = ($st->chargers ?? collect())->where('status', 'Available')->count();
                        $ratingObj = $stationRatings[$st->id] ?? null;
                        $isFav = in_array($st->id, $favoriteStationIds);
                    @endphp
                    <div class="bg-slate-950 border border-slate-800 rounded-xl p-4 flex flex-col justify-between space-y-3 text-xs">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <h3 class="font-black text-sm text-white">⚡ {{ $st->name }}</h3>
                                <p class="text-slate-400 text-[11px] mt-0.5">📍 {{ $st->city }} - {{ $st->address }} | 🕒 {{ $st->working_hours ?? '24/7' }}</p>
                            </div>
                            <form method="POST" action="{{ route('user.favorites.toggle', $st->id) }}">
                                @csrf
                                <button type="submit" title="إضافة/إزالة من المفضلة" class="px-2.5 py-1 rounded-lg border {{ $isFav ? 'bg-rose-500/20 border-rose-500/40 text-rose-400' : 'bg-slate-900 border-slate-800 text-slate-400' }}">
                                    {{ $isFav ? '❤️ مفضلة' : '🤍 أضف للمفضلة' }}
                                </button>
                            </form>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-800/80">
                            <div class="space-x-2 space-x-reverse">
                                <span class="text-emerald-400 font-bold">الشواحن المتاحة: {{ $availCount }}/{{ ($st->chargers ?? collect())->count() }}</span>
                                <span class="text-amber-400 font-bold">
                                    ⭐ {{ $ratingObj ? $ratingObj->avg_rating . ' (' . $ratingObj->reviews_count . ')' : 'جديد' }}
                                </span>
                            </div>
                            <a href="{{ route('user.portal', ['page' => 'booking', 'station_id' => $st->id, 'vehicle_id' => $defaultVehicle->id ?? null]) }}"
                               class="bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black px-3.5 py-1.5 rounded-lg transition">
                                احجز الآن
                            </a>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
        <script>
            const map = L.map('stationsMap').setView([33.5138, 36.2765], 11);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OpenStreetMap' }).addTo(map);
            const stations = @json($filteredStations);
            stations.forEach(st => {
                if (st.latitude && st.longitude) {
                    const availableCount = (st.chargers || []).filter(c => c.status === 'Available').length;
                    const marker = L.marker([parseFloat(st.latitude), parseFloat(st.longitude)]).addTo(map);
                    marker.bindPopup(`
                        <div dir="rtl" style="font-family:Cairo,sans-serif; min-width:185px;">
                            <div style="font-weight:800; color:#34d399; font-size:13px;">⚡ ${st.name}</div>
                            <div style="font-size:11px; color:#cbd5e1; margin-top:2px;">📍 ${st.city} - ${st.address}</div>
                            <div style="font-size:11px; color:#38bdf8; margin-top:4px;">الشواحن المتاحة: <b>${availableCount}</b></div>
                            <a href="{{ route('user.portal') }}?page=booking&station_id=${st.id}&vehicle_id={{ $defaultVehicle->id ?? '' }}"
                               style="display:block; text-align:center; margin-top:8px; background:#10b981; color:#020617; font-weight:800; padding:6px 8px; border-radius:8px; text-decoration:none; font-size:11px;">
                                حجز موعد في هذه المحطة
                            </a>
                        </div>
                    `);
                }
            });
        </script>

    @elseif($page === 'favorites')
        <!-- واجهة المحطات المفضلة المستقلة (FR-094 -> FR-096) -->
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-4 shadow-xl">
            @if($favoriteStations->isEmpty())
                <div class="text-center py-10 space-y-3">
                    <div class="text-3xl">🤍</div>
                    <p class="text-xs text-slate-400">لم تقم بإضافة أي محطة إلى قائمة المفضلة بعد.</p>
                    <a href="{{ route('user.portal', ['page' => 'map']) }}" class="inline-block bg-emerald-500 text-slate-950 font-black px-4 py-2 rounded-xl text-xs">
                        استعرض المحطات وأضفها للمفضلة
                    </a>
                </div>
            @else
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    @foreach($favoriteStations as $st)
                        <div class="bg-slate-950 border border-slate-800 rounded-xl p-4 space-y-3 text-xs">
                            <div class="flex items-center justify-between">
                                <h3 class="font-black text-sm text-white">❤️ {{ $st->name }} ({{ $st->city }})</h3>
                                <form method="POST" action="{{ route('user.favorites.toggle', $st->id) }}">
                                    @csrf
                                    <button type="submit" class="text-rose-400 hover:underline text-[11px] font-bold">إزالة من المفضلة</button>
                                </form>
                            </div>
                            <p class="text-slate-400">📍 {{ $st->address }} | الشواحن المتاحة: <b class="text-emerald-400">{{ $st->chargers->where('status', 'Available')->count() }}</b></p>
                            <a href="{{ route('user.portal', ['page' => 'booking', 'station_id' => $st->id, 'vehicle_id' => $defaultVehicle->id ?? null]) }}"
                               class="block text-center bg-emerald-500 text-slate-950 font-black py-2 rounded-xl">
                                حجز موعد في هذه المحطة ⚡
                            </a>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

    @elseif($page === 'booking')
        <!-- 2. واجهة حجز موعد شحن المستقلة (بتوقيت دمشق Asia/Damascus) -->
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-5 shadow-xl max-w-2xl mx-auto">
            @if($vehicles->isEmpty())
                <div class="bg-amber-950/60 border border-amber-500/40 p-4 rounded-xl text-xs text-amber-200 space-y-3">
                    <div class="font-bold">⚠️ يجب إضافة مركبتك الكهربائية أولاً قبل الحجز!</div>
                    <a href="{{ route('user.portal', ['page' => 'vehicles']) }}" class="inline-block bg-amber-500 text-slate-950 font-black px-4 py-2 rounded-xl">
                        🚗 الذهاب لواجهة إضافة مركبة
                    </a>
                </div>
            @endif

            <form method="GET" action="{{ route('user.portal') }}" class="space-y-4 text-xs">
                <input type="hidden" name="page" value="booking">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-slate-300 mb-1.5 font-semibold">1. اختر مركبتك الكهربائية</label>
                        <select name="vehicle_id" required onchange="this.form.submit()" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none">
                            <option value="">-- اختر المركبة --</option>
                            @foreach($vehicles as $v)
                                <option value="{{ $v->id }}" {{ request('vehicle_id', $defaultVehicle->id ?? '') == $v->id ? 'selected' : '' }}>
                                    {{ $v->manufacturer }} {{ $v->model }} ({{ $v->connectors }}) {{ $v->is_default ? '⭐' : '' }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-slate-300 mb-1.5 font-semibold">2. اختر محطة الشحن</label>
                        <select name="station_id" required onchange="this.form.submit()" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none">
                            <option value="">-- اختر المحطة --</option>
                            @foreach($stations as $st)
                                <option value="{{ $st->id }}" {{ request('station_id') == $st->id ? 'selected' : '' }}>
                                    {{ $st->name }} ({{ $st->city }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </form>

            @if(request()->filled(['vehicle_id', 'station_id']))
                @if($compatibleChargers->isEmpty())
                    <div class="bg-rose-950/70 border border-rose-500/40 p-4 rounded-xl text-xs text-rose-200">
                        ⚠️ لا توجد شواحن متاحة حالياً في هذه المحطة تتوافق مع مقبس أو قدرة سيارتك.
                    </div>
                @else
                    @php
                        $selectedBookingVehicle = $vehicles->firstWhere('id', (int) request('vehicle_id'));
                    @endphp
                    <form method="POST" action="{{ route('user.reservations.store') }}" class="space-y-4 text-xs pt-4 border-t border-slate-800">
                        @csrf
                        <input type="hidden" name="vehicle_id" value="{{ request('vehicle_id') }}">

                        <div>
                            <label class="block text-emerald-400 mb-1.5 font-bold">3. الشواحن المتوافقة المتاحة (تم اختيار الأول تلقائياً ويمكنك تغييره)</label>
                            <select id="booking_charger_id" name="charger_id" required class="w-full bg-slate-950 border border-emerald-500/40 rounded-xl px-3.5 py-2.5 text-white outline-none">
                                @foreach($compatibleChargers as $ch)
                                    @php
                                        $chUnitPrice = method_exists($automationService, 'getUnitPriceForCharger')
                                            ? (float) $automationService->getUnitPriceForCharger($ch)
                                            : ($ch->type === 'AC' ? $acPriceSyp : $dcPriceSyp);
                                    @endphp
                                    <option value="{{ $ch->id }}"
                                            data-type="{{ $ch->type }}"
                                            data-power="{{ (float) $ch->max_power_kw }}"
                                            data-price="{{ $chUnitPrice }}"
                                            {{ ($autoSelectedCharger && $autoSelectedCharger->id == $ch->id) ? 'selected' : '' }}>
                                        شاحن {{ $ch->code }} — ({{ $ch->type }} | {{ $ch->max_power_kw }} kW | {{ number_format($chUnitPrice) }} ل.س/kWh)
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block text-slate-300 mb-1.5">نسبة البطارية الحالية Current SOC (%)</label>
                                <input id="booking_current_soc" type="number" name="current_soc" min="0" max="99" value="{{ old('current_soc', 20) }}" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none">
                            </div>
                            <div>
                                <label class="block text-slate-300 mb-1.5">النسبة المستهدفة Target SOC (%)</label>
                                <input id="booking_target_soc" type="number" name="target_soc" min="1" max="100" value="{{ old('target_soc', 80) }}" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none">
                            </div>
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block text-slate-300 mb-1.5">تاريخ الحجز (بتوقيت دمشق)</label>
                                <input type="date" name="date" value="{{ old('date', $damascusNow->format('Y-m-d')) }}" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none">
                            </div>
                            <div>
                                <label class="block text-slate-300 mb-1.5">وقت البدء (بتوقيت دمشق)</label>
                                <input id="booking_start_time" type="time" name="start_time" value="{{ old('start_time', $damascusNow->format('H:i')) }}" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none">
                            </div>
                        </div>

                        <!-- بطاقة الملخص التقديري الفوري (مربوطة بالتسعيرة الديناميكية للنظام) -->
                        <div class="bg-slate-950 border border-emerald-500/30 rounded-2xl p-4 space-y-3">
                            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-800 pb-2.5">
                                <span class="font-extrabold text-emerald-400">📊 الملخص التقديري للشحن قبل التأكيد</span>
                                <span id="est_unit_price_badge" class="text-[11px] bg-slate-900 border border-slate-800 text-slate-300 px-2.5 py-1 rounded-lg font-bold">
                                    التعرفة الحالية: -- ل.س/kWh
                                </span>
                            </div>

                            <div id="est_error_box" class="hidden bg-rose-950/70 border border-rose-500/40 text-rose-200 px-3 py-2 rounded-xl text-[11px] font-bold"></div>

                            <div class="grid grid-cols-2 md:grid-cols-4 gap-2.5 text-center">
                                <div class="bg-slate-900 border border-slate-800 rounded-xl p-3">
                                    <div class="text-[10px] text-slate-400">التكلفة التقريبية</div>
                                    <div id="est_cost" class="font-black text-amber-400 text-sm mt-1">-- ل.س</div>
                                </div>
                                <div class="bg-slate-900 border border-slate-800 rounded-xl p-3">
                                    <div class="text-[10px] text-slate-400">الطاقة المطلوبة</div>
                                    <div id="est_energy" class="font-black text-cyan-400 text-sm mt-1">-- kWh</div>
                                </div>
                                <div class="bg-slate-900 border border-slate-800 rounded-xl p-3">
                                    <div class="text-[10px] text-slate-400">المدة التقديرية</div>
                                    <div id="est_duration" class="font-black text-emerald-400 text-sm mt-1">-- دقيقة</div>
                                </div>
                                <div class="bg-slate-900 border border-slate-800 rounded-xl p-3">
                                    <div class="text-[10px] text-slate-400">الانتهاء المتوقع</div>
                                    <div id="est_end_time" class="font-black text-white text-sm mt-1">--:--</div>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] pt-1">
                                <span id="est_power_info" class="text-slate-400">القدرة الفعلية: -- kW</span>
                                <span id="est_wallet_status" class="font-bold"></span>
                            </div>

                            <p class="text-[10px] text-slate-500 leading-relaxed">
                                * التكلفة والمدة تقديريتان بناءً على التسعيرة الحالية المعتمدة من الإدارة، وتُحتسب الفاتورة النهائية وفق الطاقة المستهلكة فعلياً أثناء الجلسة@if($overstayFeeSyp > 0) (غرامة التأخير بعد مهلة السماح 10 دقائق: {{ number_format($overstayFeeSyp) }} ل.س لكل 5 دقائق)@endif.
                            </p>
                        </div>

                        <button type="submit" class="w-full bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black py-3 rounded-xl transition">
                            تأكيد الحجز الآن ⚡
                        </button>
                    </form>

                    <script>
                        (function () {
                            const vehicle = {
                                battery: {{ (float) ($selectedBookingVehicle->battery_capacity ?? 0) }},
                                acMax: {{ (float) ($selectedBookingVehicle->ac_max ?? 0) }},
                                dcMax: {{ (float) ($selectedBookingVehicle->dc_max ?? 0) }}
                            };
                            const walletBalance = {{ (float) ($wallet->balance ?? 0) }};

                            const chargerSelect   = document.getElementById('booking_charger_id');
                            const currentSocInput = document.getElementById('booking_current_soc');
                            const targetSocInput  = document.getElementById('booking_target_soc');
                            const startTimeInput  = document.getElementById('booking_start_time');

                            const costEl       = document.getElementById('est_cost');
                            const energyEl     = document.getElementById('est_energy');
                            const durationEl   = document.getElementById('est_duration');
                            const endTimeEl    = document.getElementById('est_end_time');
                            const unitBadgeEl  = document.getElementById('est_unit_price_badge');
                            const powerInfoEl  = document.getElementById('est_power_info');
                            const walletEl     = document.getElementById('est_wallet_status');
                            const errorBoxEl   = document.getElementById('est_error_box');

                            const fmt = new Intl.NumberFormat('en-US');

                            function formatEndTime(startStr, addMin) {
                                if (!startStr || !startStr.includes(':')) return '--:--';
                                const parts = startStr.split(':').map(Number);
                                if (isNaN(parts[0]) || isNaN(parts[1])) return '--:--';
                                const total = (parts[0] * 60) + parts[1] + addMin;
                                const nextDay = total >= 1440;
                                const wrapped = ((total % 1440) + 1440) % 1440;
                                const hh = String(Math.floor(wrapped / 60)).padStart(2, '0');
                                const mm = String(wrapped % 60).padStart(2, '0');
                                return `${hh}:${mm}` + (nextDay ? ' (+1)' : '');
                            }

                            function updateEstimate() {
                                const opt = chargerSelect.options[chargerSelect.selectedIndex];
                                if (!opt) return;

                                const chargerType  = opt.dataset.type || 'AC';
                                const chargerPower = parseFloat(opt.dataset.power || '0');
                                const unitPrice    = parseFloat(opt.dataset.price || '0');

                                unitBadgeEl.textContent = `التعرفة الحالية (${chargerType}): ${fmt.format(Math.round(unitPrice))} ل.س/kWh`;

                                const currentSoc = parseFloat(currentSocInput.value);
                                const targetSoc  = parseFloat(targetSocInput.value);

                                if (isNaN(currentSoc) || isNaN(targetSoc) || currentSoc < 0 || currentSoc > 99 || targetSoc < 1 || targetSoc > 100 || targetSoc <= currentSoc) {
                                    errorBoxEl.textContent = 'يرجى إدخال نسبة مستهدفة (Target SOC) أعلى من نسبة البطارية الحالية (Current SOC).';
                                    errorBoxEl.classList.remove('hidden');
                                    costEl.textContent     = '-- ل.س';
                                    energyEl.textContent   = '-- kWh';
                                    durationEl.textContent = '-- دقيقة';
                                    endTimeEl.textContent  = '--:--';
                                    walletEl.textContent   = '';
                                    return;
                                }

                                const vehicleMaxPower = chargerType === 'AC' ? vehicle.acMax : vehicle.dcMax;
                                const actualPower = Math.min(chargerPower, vehicleMaxPower);

                                if (actualPower <= 0 || vehicle.battery <= 0) {
                                    errorBoxEl.textContent = 'تعذر حساب التقدير لأن بيانات قدرة الشحن أو البطارية غير صالحة.';
                                    errorBoxEl.classList.remove('hidden');
                                    return;
                                }

                                errorBoxEl.classList.add('hidden');

                                const socDiff = targetSoc - currentSoc;
                                const rawEnergy = (vehicle.battery * socDiff) / 100;
                                const requiredEnergy = Math.round(rawEnergy * 100) / 100;
                                const durationMin = Math.ceil((rawEnergy / actualPower) * 60);
                                const estimatedCost = Math.round(requiredEnergy * unitPrice);

                                const hours = Math.floor(durationMin / 60);
                                const remMin = durationMin % 60;
                                const durationLabel = hours > 0 ? `${durationMin} د (${hours}س ${remMin}د)` : `${durationMin} دقيقة`;

                                costEl.textContent      = `${fmt.format(estimatedCost)} ل.س`;
                                energyEl.textContent    = `${requiredEnergy} kWh`;
                                durationEl.textContent  = durationLabel;
                                endTimeEl.textContent   = formatEndTime(startTimeInput.value, durationMin);
                                powerInfoEl.textContent = `القدرة الفعلية للشحن: ${actualPower} kW`;

                                if (walletBalance >= estimatedCost) {
                                    walletEl.className = 'font-bold text-emerald-400';
                                    walletEl.textContent = `✅ رصيد المحفظة كافٍ (المتبقي المتوقع: ${fmt.format(Math.round(walletBalance - estimatedCost))} ل.س)`;
                                } else {
                                    walletEl.className = 'font-bold text-amber-400';
                                    walletEl.textContent = `⚠️ رصيد المحفظة (${fmt.format(Math.round(walletBalance))} ل.س) أقل من التكلفة — يمكنك الدفع نقداً أو تعبئة المحفظة`;
                                }
                            }

                            [chargerSelect, currentSocInput, targetSocInput, startTimeInput].forEach(el => {
                                if (el) {
                                    el.addEventListener('input', updateEstimate);
                                    el.addEventListener('change', updateEstimate);
                                }
                            });

                            updateEstimate();
                        })();
                    </script>
                @endif
            @else
                <div class="bg-slate-950 border border-slate-800 p-4 rounded-xl text-xs text-slate-400 text-center">
                    اختر المركبة والمحطة في الأعلى لإظهار الشواحن المتوافقة وحساب الطاقة والوقت والتكلفة التقريبية تلقائياً.
                </div>
            @endif
        </div>

    @elseif($page === 'session')
        <!-- 3. واجهة الجلسة النشطة (حساب تلقائي مع الزمن الفعلي) وإيقاف المستخدم UserStop والدفع -->
        @if(!$activeSession)
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-8 text-center space-y-3 shadow-xl">
                <div class="text-3xl">🔌</div>
                <h3 class="font-bold text-base text-white">لا توجد جلسة شحن نشطة أو فاتورة معلقة حالياً</h3>
                <a href="{{ route('user.portal', ['page' => 'booking']) }}" class="inline-block bg-emerald-500 text-slate-950 font-black px-5 py-2.5 rounded-xl text-xs">
                    📅 احجز موعد شحن جديد
                </a>
            </div>
        @else
            <div class="bg-slate-900 border-2 border-emerald-500/50 rounded-2xl p-6 shadow-2xl space-y-5">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-800 pb-4">
                    <div>
                        <span class="bg-emerald-500 text-slate-950 text-[11px] font-black px-2.5 py-0.5 rounded-lg">⚡ جلسة شحن رقم #{{ $activeSession->id }}</span>
                        <h3 class="text-base font-black text-white mt-1.5">
                            محطة: {{ $activeSession->reservation->station->name ?? '-' }} — شاحن ({{ $activeSession->reservation->charger->code ?? '-' }})
                        </h3>
                    </div>
                    <div class="text-xs font-bold px-3.5 py-1.5 rounded-xl bg-cyan-500/20 text-cyan-300">
                        {{ $activeSession->charging_status === 'InProgress' ? 'قيد الشحن الفعلي (InProgress)' : 'مكتملة وبانتظار السداد (Completed)' }}
                    </div>
                </div>

                <div class="grid grid-cols-2 md:grid-cols-4 gap-3 text-xs">
                    <div class="bg-slate-950 border border-slate-800 p-3.5 rounded-xl">
                        <div class="text-slate-400">المركبة</div>
                        <div class="font-bold text-white mt-1">{{ $activeSession->reservation->vehicle->manufacturer ?? '' }} {{ $activeSession->reservation->vehicle->model ?? '' }}</div>
                    </div>
                    <div class="bg-slate-950 border border-slate-800 p-3.5 rounded-xl">
                        <div class="text-slate-400">نسبة البطارية (SOC)</div>
                        <div class="font-black text-emerald-400 text-sm mt-1">{{ $activeSession->current_soc }}% / {{ $activeSession->target_soc }}%</div>
                    </div>
                    <div class="bg-slate-950 border border-slate-800 p-3.5 rounded-xl">
                        <div class="text-slate-400">الطاقة المستلمة والقدرة</div>
                        <div class="font-bold text-cyan-400 mt-1">{{ $activeSession->energy_delivered_kwh }} kWh ({{ $activeSession->actual_power_kw }} kW)</div>
                    </div>
                    <div class="bg-slate-950 border border-slate-800 p-3.5 rounded-xl">
                        <div class="text-slate-400">التكلفة الحالية</div>
                        <div class="font-black text-amber-400 text-sm mt-1">{{ number_format($activeSession->final_cost) }} ل.س</div>
                    </div>
                </div>

                <div class="w-full bg-slate-950 rounded-full h-3.5 border border-slate-800 overflow-hidden">
                    <div class="bg-gradient-to-l from-emerald-400 to-cyan-500 h-3.5 rounded-full transition-all duration-500"
                         style="width: {{ min(100, max(5, $activeSession->current_soc)) }}%"></div>
                </div>

                @if($activeSession->charging_status === 'InProgress')
                    @php
                        $startCarbon = \Carbon\Carbon::parse($activeSession->actual_start_time);
                        $elapsedSec = max(0, $startCarbon->diffInSeconds(\Carbon\Carbon::now('Asia/Damascus'), false));
                        $elapsedMin = floor($elapsedSec / 60);
                        $remSec = $elapsedSec % 60;
                    @endphp
                    <div class="bg-slate-950 border border-cyan-500/30 p-3.5 rounded-xl flex flex-wrap items-center justify-between gap-2 text-xs">
                        <span class="text-slate-300">
                            ⏱️ الزمن الفعلي المنقضي منذ بدء الجلسة: <b class="text-cyan-400">{{ $elapsedMin }} دقيقة و {{ $remSec }} ثانية</b>
                            (تُحسب الطاقة والنسبة رياضياً حسب قدرة الشاحن <b>{{ $activeSession->actual_power_kw }} kW</b>)
                        </span>
                        <span class="text-[11px] text-emerald-400 animate-pulse font-bold">● تحديث تلقائي مع الزمن كل 15 ثانية</span>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 pt-2">
                        <form method="POST" action="{{ route('user.sessions.simulate', $activeSession->id) }}">
                            @csrf
                            <button type="submit" class="w-full bg-cyan-500 hover:bg-cyan-400 text-slate-950 font-black py-3 rounded-xl text-xs transition">
                                🔄 تحديث القراءة اللحظية الآن (حسب الزمن الفعلي)
                            </button>
                        </form>

                        <!-- زر إيقاف الشحن المبكر بطلب المستخدم (User Stop - FR-062) -->
                        <form method="POST" action="{{ route('user.sessions.stop', $activeSession->id) }}" onsubmit="return confirm('هل تريد إيقاف الشحن عند النسبة الحالية والاكتفاء بالطاقة المشحونة؟');">
                            @csrf
                            <button type="submit" class="w-full bg-rose-600 hover:bg-rose-500 text-white font-black py-3 rounded-xl text-xs transition">
                                🛑 إيقاف الشحن الآن (User Stop)
                            </button>
                        </form>
                    </div>

                    <script>
                        setTimeout(function () {
                            window.location.reload();
                        }, 15000);
                    </script>
                @elseif($activeSession->charging_status === 'Completed' && is_null($activeSession->vacated_at))
                    <div class="bg-amber-950/60 border border-amber-500/40 p-4 rounded-xl text-xs text-amber-200 font-semibold">
                        ⏳ اكتمل الشحن ({{ $activeSession->session_end_reason }}) وبدأت مهلة السماح المجانية (10 دقائق) حتى الساعة <b>{{ \Carbon\Carbon::parse($activeSession->grace_period_end_time)->timezone('Asia/Damascus')->format('H:i') }}</b>. يرجى مغادرة الموقف ليقوم مدير المحطة بتأكيد المغادرة وإصدار الفاتورة.
                    </div>
                @elseif($activeSession->charging_status === 'Completed' && !is_null($activeSession->vacated_at))
                    <!-- بطاقات الدفع التفاعلية: المحفظة الإلكترونية (Wallet) أو نقداً (Cash) -->
                    <div class="bg-slate-950 border border-emerald-500/40 p-5 rounded-2xl space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-800 pb-3">
                            <div>
                                <span class="text-xs font-extrabold text-emerald-400">🧾 فاتورة الشحن النهائية المستحقة للسداد</span>
                                <div class="text-[11px] text-slate-400 mt-0.5">
                                    تكلفة الطاقة: <b>{{ number_format(max(0, $activeSession->final_cost - $activeSession->overstay_fee_accrued)) }} ل.س</b> |
                                    غرامة التأخير: <b class="text-rose-400">{{ number_format($activeSession->overstay_fee_accrued) }} ل.س</b>
                                </div>
                            </div>
                            <div class="text-left">
                                <div class="text-[10px] text-slate-400">المبلغ الإجمالي</div>
                                <div class="text-xl font-black text-white">{{ number_format($activeSession->final_cost) }} <span class="text-xs text-emerald-400">ل.س</span></div>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <!-- الدفع عبر المحفظة الإلكترونية (Wallet) -->
                            <form method="POST" action="{{ route('user.sessions.pay', $activeSession->id) }}" class="bg-slate-900 border {{ $wallet->balance >= $activeSession->final_cost ? 'border-emerald-500/50' : 'border-rose-500/40' }} rounded-xl p-4 flex flex-col justify-between space-y-3">
                                @csrf
                                <input type="hidden" name="payment_method" value="Wallet">
                                <div class="space-y-1.5">
                                    <div class="flex items-center justify-between">
                                        <span class="font-black text-xs text-emerald-400">💳 الدفع عبر المحفظة (Wallet)</span>
                                        <span class="text-[10px] px-2 py-0.5 rounded-full {{ $wallet->balance >= $activeSession->final_cost ? 'bg-emerald-500/20 text-emerald-300' : 'bg-rose-500/20 text-rose-300' }}">
                                            {{ $wallet->balance >= $activeSession->final_cost ? 'الرصيد كافٍ' : 'الرصيد غير كافٍ' }}
                                        </span>
                                    </div>
                                    <div class="text-xs text-slate-300">رصيدك الحالي: <b class="text-white">{{ number_format($wallet->balance) }} ل.س</b></div>
                                    @if($wallet->balance >= $activeSession->final_cost)
                                        <div class="text-[11px] text-slate-400">المتبقي بعد السداد: <b class="text-emerald-400">{{ number_format($wallet->balance - $activeSession->final_cost) }} ل.س</b></div>
                                    @else
                                        <div class="text-[11px] text-rose-400">ينقصك <b>{{ number_format($activeSession->final_cost - $wallet->balance) }} ل.س</b> (اطلب التعبئة من مدير المحطة أو ادفع نقداً).</div>
                                    @endif
                                </div>
                                <button type="submit" class="w-full bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black py-2.5 rounded-xl text-xs transition">
                                    ⚡ سداد الآن من المحفظة ({{ number_format($activeSession->final_cost) }} ل.س)
                                </button>
                            </form>

                            <!-- الدفع نقداً (Cash) -->
                            <form method="POST" action="{{ route('user.sessions.pay', $activeSession->id) }}" class="bg-slate-900 border border-slate-800 rounded-xl p-4 flex flex-col justify-between space-y-3">
                                @csrf
                                <input type="hidden" name="payment_method" value="Cash">
                                <div class="space-y-1.5">
                                    <div class="font-black text-xs text-cyan-400">💵 الدفع نقداً (Cash)</div>
                                    <p class="text-[11px] text-slate-400 leading-relaxed">سداد المبلغ نقداً بالليرة السورية مباشرة لدى مكتب مدير المحطة لتحرير الشاحن وإغلاق الفاتورة.</p>
                                </div>
                                <button type="submit" class="w-full bg-cyan-500 hover:bg-cyan-400 text-slate-950 font-black py-2.5 rounded-xl text-xs transition">
                                    💵 تأكيد السداد النقدي ({{ number_format($activeSession->final_cost) }} ل.س)
                                </button>
                            </form>
                        </div>
                    </div>
                @endif
            </div>
        @endif

    @elseif($page === 'vehicles')
        <!-- 4. واجهة المركبات (اختيار سريع من الـ Dataset المعتمدة + إضافة/تعديل/حذف/تعيين افتراضية) -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
            <div class="lg:col-span-5 bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-4 shadow-xl">
                <h3 class="font-bold text-sm text-emerald-400 border-b border-slate-800 pb-2.5">➕ إضافة مركبة كهربائية جديدة</h3>

                <!-- قائمة الاختيار السريع للسيارات العشر المعتمدة في ملف الـ Dataset -->
                <div class="bg-slate-950 border border-emerald-500/30 p-3 rounded-xl space-y-1.5 text-xs">
                    <label class="block text-emerald-400 font-bold">⚡ تعبئة تلقائية من السيارات المعتمدة (Dataset):</label>
                    <select onchange="fillApprovedVehicle(this.value)" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-white outline-none">
                        <option value="">-- اختر سيارة معتمدة لتعبئة بياناتها تلقائياً --</option>
                        @foreach($approvedDatasetVehicles as $idx => $av)
                            <option value="{{ $idx }}">{{ $av['manufacturer'] }} {{ $av['model'] }} ({{ $av['battery'] }}kWh - {{ $av['connectors'] }})</option>
                        @endforeach
                    </select>
                </div>

                <form method="POST" action="{{ route('user.vehicles.store') }}" class="space-y-3 text-xs">
                    @csrf
                    <div class="grid grid-cols-2 gap-2.5">
                        <div>
                            <label class="block text-slate-300 mb-1 font-semibold">الشركة المصنعة</label>
                            <input type="text" id="v_manufacturer" name="manufacturer" required placeholder="Tesla" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white outline-none">
                        </div>
                        <div>
                            <label class="block text-slate-300 mb-1 font-semibold">الموديل</label>
                            <input type="text" id="v_model" name="model" required placeholder="Model 3" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white outline-none">
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-2.5">
                        <div>
                            <label class="block text-slate-300 mb-1 font-semibold">سنة الصنع</label>
                            <input type="number" id="v_year" name="year" value="2025" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white outline-none">
                        </div>
                        <div>
                            <label class="block text-slate-300 mb-1 font-semibold">سعة البطارية (kWh)</label>
                            <input type="number" step="0.1" id="v_battery" name="battery_capacity" required placeholder="75" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white outline-none">
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-2.5">
                        <div>
                            <label class="block text-slate-300 mb-1 font-semibold">قدرة AC (kW)</label>
                            <input type="number" step="0.1" id="v_ac" name="ac_max" value="11" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white outline-none">
                        </div>
                        <div>
                            <label class="block text-slate-300 mb-1 font-semibold">قدرة DC (kW)</label>
                            <input type="number" step="0.1" id="v_dc" name="dc_max" value="250" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white outline-none">
                        </div>
                    </div>
                    <div>
                        <label class="block text-slate-300 mb-1 font-semibold">المقابس المدعومة</label>
                        <select id="v_connectors" name="connectors" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white outline-none">
                            <option value="Type 2, CCS2">Type 2, CCS2</option>
                            <option value="Type 2, CHAdeMO">Type 2, CHAdeMO</option>
                            <option value="CCS2">CCS2 فقط</option>
                            <option value="Type 2">Type 2 فقط</option>
                            <option value="CHAdeMO">CHAdeMO</option>
                        </select>
                    </div>
                    <button type="submit" class="w-full bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black py-3 rounded-xl transition">
                        حفظ المركبة في حسابي
                    </button>
                </form>
            </div>

            <div class="lg:col-span-7 bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-4 shadow-xl">
                <h3 class="font-bold text-sm text-white border-b border-slate-800 pb-2.5">🚘 قائمة مركباتي المسجلة ({{ $vehicles->count() }})</h3>
                @if($vehicles->isEmpty())
                    <p class="text-xs text-slate-500 text-center py-10">لا توجد مركبات مضافة حتى الآن.</p>
                @else
                    <div class="space-y-3 text-xs">
                        @foreach($vehicles as $v)
                            <div class="bg-slate-950 border {{ $v->is_default ? 'border-emerald-500/60' : 'border-slate-800' }} p-4 rounded-xl space-y-3">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <div class="font-extrabold text-white text-sm">
                                            {{ $v->manufacturer }} {{ $v->model }} ({{ $v->year }})
                                            @if($v->is_default)
                                                <span class="bg-emerald-500/20 text-emerald-300 text-[10px] px-2 py-0.5 rounded-full mr-1">⭐ الافتراضية</span>
                                            @endif
                                        </div>
                                        <div class="text-slate-400 mt-1">سعة البطارية: <b class="text-emerald-400">{{ $v->battery_capacity }} kWh</b> | AC: {{ $v->ac_max }}kW | DC: {{ $v->dc_max }}kW</div>
                                        <div class="text-slate-400">المقابس: <span class="text-cyan-400 font-bold">{{ $v->connectors }}</span></div>
                                    </div>

                                    <div class="flex flex-wrap items-center gap-1.5">
                                        @if(!$v->is_default)
                                            <form method="POST" action="{{ route('user.vehicles.default', $v->id) }}">
                                                @csrf
                                                <button type="submit" class="bg-slate-800 hover:bg-slate-700 text-amber-300 px-2.5 py-1.5 rounded-lg text-[11px] font-bold">
                                                    ⭐ تعيين كافتراضية
                                                </button>
                                            </form>
                                        @endif

                                        <button type="button" onclick="document.getElementById('edit-vehicle-{{ $v->id }}').classList.toggle('hidden')"
                                            class="bg-cyan-500/20 text-cyan-300 px-2.5 py-1.5 rounded-lg text-[11px] font-bold">
                                            ✏️ تعديل
                                        </button>

                                        <form method="POST" action="{{ route('user.vehicles.destroy', $v->id) }}" onsubmit="return confirm('هل أنت متأكد من حذف هذه المركبة؟');">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="bg-rose-600/20 hover:bg-rose-600 text-rose-300 hover:text-white px-2.5 py-1.5 rounded-lg text-[11px] font-bold">
                                                🗑️ حذف
                                            </button>
                                        </form>
                                    </div>
                                </div>

                                <!-- نموذج تعديل المركبة المنسدل (FR-020) -->
                                <form id="edit-vehicle-{{ $v->id }}" method="POST" action="{{ route('user.vehicles.update', $v->id) }}" class="hidden pt-3 border-t border-slate-800 grid grid-cols-2 md:grid-cols-3 gap-2">
                                    @csrf
                                    @method('PUT')
                                    <input type="text" name="manufacturer" value="{{ $v->manufacturer }}" required class="bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5 text-white">
                                    <input type="text" name="model" value="{{ $v->model }}" required class="bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5 text-white">
                                    <input type="number" step="0.1" name="battery_capacity" value="{{ $v->battery_capacity }}" required class="bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5 text-white">
                                    <input type="number" step="0.1" name="ac_max" value="{{ $v->ac_max }}" class="bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5 text-white">
                                    <input type="number" step="0.1" name="dc_max" value="{{ $v->dc_max }}" class="bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5 text-white">
                                    <input type="text" name="connectors" value="{{ $v->connectors }}" required class="bg-slate-900 border border-slate-700 rounded-lg px-2.5 py-1.5 text-white">
                                    <button type="submit" class="col-span-full bg-cyan-500 text-slate-950 font-black py-1.5 rounded-lg">حفظ التعديلات</button>
                                </form>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
        <script>
            const approvedVehicles = @json($approvedDatasetVehicles);
            function fillApprovedVehicle(idx) {
                if (idx === '' || !approvedVehicles[idx]) return;
                const v = approvedVehicles[idx];
                document.getElementById('v_manufacturer').value = v.manufacturer;
                document.getElementById('v_model').value = v.model;
                document.getElementById('v_year').value = v.year;
                document.getElementById('v_battery').value = v.battery;
                document.getElementById('v_ac').value = v.ac;
                document.getElementById('v_dc').value = v.dc;
                document.getElementById('v_connectors').value = v.connectors;
            }
        </script>

    @elseif($page === 'wallet')
        <!-- 5. واجهة محفظة الحساب والعمليات المستقلة -->
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-5 shadow-xl">
            <div class="flex flex-wrap items-center justify-between gap-4 border-b border-slate-800 pb-4">
                <div>
                    <h3 class="font-bold text-sm text-white">رصيد المحفظة الإلكترونية (بالليرة السورية)</h3>
                    <p class="text-xs text-slate-400 mt-1">يمكنك تعبئة المحفظة نقداً عبر مدير المحطة واستخدامها لسداد فواتير الشحن مباشرة</p>
                </div>
                <div class="bg-slate-950 border border-emerald-500/30 px-6 py-3 rounded-2xl text-left">
                    <div class="text-xl font-black text-emerald-400">{{ number_format($wallet->balance) }} ل.س</div>
                </div>
            </div>

            <div class="space-y-2.5">
                <h4 class="text-xs font-bold text-slate-300">📊 سجل حركات المحفظة (Wallet Transactions):</h4>
                @if($walletTransactions->isEmpty())
                    <p class="text-xs text-slate-500 text-center py-8">لا توجد حركات مالية مسجلة حتى الآن.</p>
                @else
                    @foreach($walletTransactions as $tx)
                        <div class="bg-slate-950 border border-slate-800 px-4 py-3 rounded-xl flex items-center justify-between text-xs">
                            <div>
                                <div class="font-bold {{ $tx->type === 'Deposit' ? 'text-emerald-400' : 'text-amber-400' }}">
                                    {{ $tx->type === 'Deposit' ? '➕ إيداع وتعبئة رصيد' : '⚡ سداد فاتورة جلسة شحن' }}
                                </div>
                                <div class="text-[11px] text-slate-400 mt-0.5">{{ $tx->reference }} | {{ $tx->created_at?->timezone('Asia/Damascus')->format('Y-m-d H:i') }}</div>
                            </div>
                            <div class="text-left">
                                <div class="font-black {{ $tx->type === 'Deposit' ? 'text-emerald-400' : 'text-rose-400' }}">
                                    {{ $tx->type === 'Deposit' ? '+' : '-' }}{{ number_format($tx->amount) }} ل.س
                                </div>
                                <div class="text-[10px] text-slate-500">الرصيد بعدها: {{ number_format($tx->balance_after) }} ل.س</div>
                            </div>
                        </div>
                    @endforeach
                @endif
            </div>
        </div>

    @elseif($page === 'reservations')
        <!-- 6. واجهة سجل الحجوزات المستقلة -->
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-4 shadow-xl">
            @if($reservations->isEmpty())
                <p class="text-xs text-slate-500 text-center py-8">لا توجد حجوزات مسجلة حتى الآن.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-right text-xs">
                        <thead class="bg-slate-950 text-slate-400 border-b border-slate-800">
                            <tr>
                                <th class="p-3">#</th>
                                <th class="p-3">المحطة والشاحن</th>
                                <th class="p-3">المركبة</th>
                                <th class="p-3">التاريخ والوقت</th>
                                <th class="p-3">الطاقة والمدة</th>
                                <th class="p-3">الحالة</th>
                                <th class="p-3">إجراء</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-800">
                            @foreach($reservations as $res)
                                <tr>
                                    <td class="p-3 font-bold">#{{ $res->id }}</td>
                                    <td class="p-3">{{ $res->station->name ?? '-' }} <span class="text-emerald-400">({{ $res->charger->code ?? '-' }})</span></td>
                                    <td class="p-3">{{ $res->vehicle->manufacturer ?? '' }} {{ $res->vehicle->model ?? '' }}</td>
                                    <td class="p-3">{{ $res->date }} | {{ $res->start_time }}</td>
                                    <td class="p-3">{{ $res->energy_required_kwh }} kWh ({{ $res->estimated_duration_min }} د)</td>
                                    <td class="p-3 font-bold">{{ $res->status }}</td>
                                    <td class="p-3">
                                        @if($res->status === 'Confirmed')
                                            <form method="POST" action="{{ route('user.reservations.cancel', $res->id) }}">
                                                @csrf
                                                <button type="submit" class="bg-rose-600 text-white px-3 py-1 rounded-lg text-[11px] font-bold">إلغاء الحجز</button>
                                            </form>
                                        @else
                                            -
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

    @elseif($page === 'history')
        <!-- واجهة سجل الشحن والمدفوعات السابقة المفلترة بالتاريخ (FR-084 & FR-091 -> FR-093) -->
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-4 shadow-xl">
            <form method="GET" action="{{ route('user.portal') }}" class="flex flex-wrap items-end gap-3 text-xs border-b border-slate-800 pb-4">
                <input type="hidden" name="page" value="history">
                <div>
                    <label class="block text-slate-400 mb-1">من تاريخ</label>
                    <input type="date" name="from_date" value="{{ request('from_date') }}" class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                </div>
                <div>
                    <label class="block text-slate-400 mb-1">إلى تاريخ</label>
                    <input type="date" name="to_date" value="{{ request('to_date') }}" class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                </div>
                <button type="submit" class="bg-emerald-500 text-slate-950 font-black px-4 py-2 rounded-xl">تصفية السجل</button>
            </form>

            @if($chargingHistory->isEmpty())
                <p class="text-xs text-slate-500 text-center py-8">لا توجد جلسات شحن سابقة في هذه الفترة.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-right text-xs">
                        <thead class="bg-slate-950 text-slate-400 border-b border-slate-800">
                            <tr>
                                <th class="p-3">#</th>
                                <th class="p-3">المحطة والشاحن</th>
                                <th class="p-3">المركبة</th>
                                <th class="p-3">الطاقة المستهلكة</th>
                                <th class="p-3">التكلفة النهائية</th>
                                <th class="p-3">حالة وطريقة الدفع</th>
                                <th class="p-3">التاريخ</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-800">
                            @foreach($chargingHistory as $chSession)
                                <tr>
                                    <td class="p-3 font-bold">#{{ $chSession->id }}</td>
                                    <td class="p-3">{{ $chSession->reservation->station->name ?? '-' }} ({{ $chSession->reservation->charger->code ?? '-' }})</td>
                                    <td class="p-3">{{ $chSession->reservation->vehicle->manufacturer ?? '' }} {{ $chSession->reservation->vehicle->model ?? '' }}</td>
                                    <td class="p-3 text-cyan-400 font-bold">{{ $chSession->energy_delivered_kwh }} kWh</td>
                                    <td class="p-3 text-emerald-400 font-black">{{ number_format($chSession->final_cost) }} ل.س</td>
                                    <td class="p-3">
                                        @if($chSession->payment && $chSession->payment->status === 'Paid')
                                            <span class="bg-emerald-500/20 text-emerald-300 px-2.5 py-1 rounded-full font-bold">
                                                مدفوع ({{ $chSession->payment->payment_method === 'Wallet' ? 'محفظة' : 'كاش' }})
                                            </span>
                                        @else
                                            <span class="bg-amber-500/20 text-amber-300 px-2.5 py-1 rounded-full font-bold">معلق (Pending)</span>
                                        @endif
                                    </td>
                                    <td class="p-3 text-slate-400">{{ $chSession->actual_start_time }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

    @elseif($page === 'reviews')
        <!-- 7. واجهة تقييم المحطات المزورة فقط (BR-012) -->
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-5 shadow-xl max-w-2xl mx-auto">
            <div class="bg-slate-950 border border-slate-800 p-3.5 rounded-xl text-xs text-slate-300">
                🔒 <b>شرط التقييم (BR-012):</b> لا يمكنك تقييم أي محطة شحن إلا بعد قيامك بزيارتها وإتمام جلسة شحن فعلية مكتملة فيها.
            </div>

            @if($visitedStations->isEmpty())
                <div class="bg-amber-950/40 border border-amber-500/30 p-6 rounded-xl text-center space-y-2">
                    <div class="text-2xl">⚠️</div>
                    <div class="text-xs font-bold text-amber-300">لم تقم بزيارة وإتمام الشحن في أي محطة حتى الآن</div>
                </div>
            @else
                <form method="POST" action="{{ route('user.reviews.store') }}" class="space-y-4 text-xs">
                    @csrf
                    <div>
                        <label class="block text-slate-300 mb-1.5 font-semibold">اختر المحطة التي زرتها:</label>
                        <select name="station_id" required class="w-full bg-slate-950 border border-emerald-500/40 rounded-xl px-3.5 py-2.5 text-white outline-none">
                            @foreach($visitedStations as $st)
                                <option value="{{ $st->id }}">✅ {{ $st->name }} ({{ $st->city }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-slate-300 mb-1.5 font-semibold">التقييم بالنجوم:</label>
                        <select name="rating" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-amber-400 font-bold outline-none">
                            <option value="5">⭐⭐⭐⭐⭐ (5/5 ممتازة)</option>
                            <option value="4">⭐⭐⭐⭐ (4/5 جيدة جداً)</option>
                            <option value="3">⭐⭐⭐ (3/5 متوسطة)</option>
                            <option value="2">⭐⭐ (2/5 مقبولة)</option>
                            <option value="1">⭐ (1/5 ضعيفة)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-slate-300 mb-1.5 font-semibold">تعليقك حول الخدمة:</label>
                        <textarea name="comment" rows="3" placeholder="اكتب تجربتك في هذه المحطة..." class="w-full bg-slate-950 border border-slate-800 rounded-xl p-3.5 text-white outline-none"></textarea>
                    </div>
                    <button type="submit" class="w-full bg-amber-500 hover:bg-amber-400 text-slate-950 font-black py-3 rounded-xl transition">
                        إرسال التقييم للمحطة
                    </button>
                </form>
            @endif

            @if($myReviews->isNotEmpty())
                <div class="pt-4 border-t border-slate-800 space-y-2 text-xs">
                    <div class="font-bold text-slate-300">تقييماتي السابقة:</div>
                    @foreach($myReviews as $rev)
                        <div class="bg-slate-950 border border-slate-800 p-3 rounded-xl flex items-center justify-between">
                            <div>
                                <div class="font-bold text-white">{{ $rev->station->name ?? '-' }}</div>
                                <div class="text-slate-400 text-[11px]">{{ $rev->comment }}</div>
                            </div>
                            <span class="text-amber-400 font-black">{{ $rev->rating }}/5 ⭐</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

    @elseif($page === 'profile')
        <!-- 8. واجهة تعديل معلومات الحساب الشخصي وإغلاق الحساب (FR-005 -> FR-008) -->
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-5 shadow-xl max-w-xl mx-auto">
            <form method="POST" action="{{ route('user.profile.update') }}" class="space-y-4 text-xs">
                @csrf
                @method('PUT')
                <div>
                    <label class="block text-slate-300 mb-1.5 font-semibold">الاسم الكامل</label>
                    <input type="text" name="full_name" value="{{ old('full_name', $user->full_name) }}" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-3 text-white outline-none">
                </div>
                <div>
                    <label class="block text-slate-300 mb-1.5 font-semibold">رقم الهاتف</label>
                    <input type="text" name="phone" value="{{ old('phone', $user->phone) }}" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-3 text-white outline-none">
                </div>
                <div>
                    <label class="block text-slate-300 mb-1.5 font-semibold">البريد الإلكتروني</label>
                    <input type="email" name="email" value="{{ old('email', $user->email) }}" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-3 text-white outline-none">
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3 pt-2 border-t border-slate-800">
                    <div>
                        <label class="block text-slate-400 mb-1.5">كلمة المرور الجديدة (اختياري)</label>
                        <input type="password" name="password" placeholder="اتركها فارغة لعدم التغيير" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-3 text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-slate-400 mb-1.5">تأكيد كلمة المرور الجديدة</label>
                        <input type="password" name="password_confirmation" placeholder="********" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-3 text-white outline-none">
                    </div>
                </div>
                <button type="submit" class="w-full bg-cyan-500 hover:bg-cyan-400 text-slate-950 font-black py-3 rounded-xl transition">
                    💾 حفظ التعديلات الشخصية
                </button>
            </form>

            @if(\Illuminate\Support\Facades\Route::has('user.account.delete'))
                <div class="pt-4 border-t border-slate-800">
                    <form method="POST" action="{{ route('user.account.delete') }}" onsubmit="return confirm('هل أنت متأكد من رغبتك في إغلاق وحذف حسابك؟');">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="w-full bg-rose-600/20 hover:bg-rose-600 text-rose-300 hover:text-white border border-rose-500/30 font-bold py-2.5 rounded-xl text-xs transition">
                            🗑️ إغلاق وحذف الحساب الشخصي (FR-008)
                        </button>
                    </form>
                </div>
            @endif
        </div>

    @elseif($page === 'support')
        <!-- 9. واجهة الدعم الفني والشكاوى مع تصنيف المشكلة (FR-102 -> FR-107) -->
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-5 shadow-xl max-w-2xl mx-auto">
            <form method="POST" action="{{ route('user.tickets.store') }}" class="space-y-3.5 text-xs">
                @csrf
                <div>
                    <label class="block text-slate-300 mb-1.5 font-semibold">نوع المشكلة (Category):</label>
                    <select name="category" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none">
                        <option value="Charger Problem">🔌 مشكلة في الشاحن (Charger Problem)</option>
                        <option value="Payment Problem">💳 مشكلة في الدفع أو المحفظة (Payment Problem)</option>
                        <option value="Reservation Problem">📅 مشكلة في الحجز (Reservation Problem)</option>
                        <option value="Account Problem">👤 مشكلة في الحساب (Account Problem)</option>
                        <option value="Other">📌 أخرى (Other)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-slate-300 mb-1.5 font-semibold">اكتب تفاصيل المشكلة أو الشكوى:</label>
                    <textarea name="message" rows="4" required placeholder="اشرح المشكلة بالتفصيل..." class="w-full bg-slate-950 border border-slate-800 rounded-xl p-3.5 text-white outline-none"></textarea>
                </div>
                <button type="submit" class="w-full bg-rose-600 hover:bg-rose-500 text-white font-black py-3 rounded-xl transition">
                    إرسال تذكرة الدعم للإدارة
                </button>
            </form>

            @if($myReports->isNotEmpty())
                <div class="pt-4 border-t border-slate-800 space-y-2.5 text-xs">
                    <h4 class="font-bold text-slate-300">تذاكر الدعم السابقة:</h4>
                    @foreach($myReports as $rep)
                        <div class="bg-slate-950 p-3.5 rounded-xl border border-slate-800 space-y-1">
                            <div class="flex items-center justify-between">
                                <span class="text-cyan-400 font-bold text-[11px]">[{{ $rep->category ?? 'General' }}]</span>
                                <span class="text-[10px] text-slate-500">{{ $rep->created_at?->timezone('Asia/Damascus')->format('Y-m-d H:i') }}</span>
                            </div>
                            <div class="text-slate-200">• {{ $rep->message }}</div>
                            @if($rep->admin_reply)
                                <div class="text-emerald-400 font-bold">↪ رد الإدارة: {{ $rep->admin_reply }}</div>
                            @else
                                <div class="text-amber-400 text-[11px]">⏳ قيد المراجعة (Open)</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

    @elseif($page === 'notifications')
        <!-- 10. واجهة الإشعارات والتنبيهات المستقلة -->
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-4 shadow-xl">
            @if($unreadCount > 0)
                <form method="POST" action="{{ route('notifications.readAll') }}" class="text-left">
                    @csrf
                    <button type="submit" class="bg-cyan-500/20 text-cyan-300 border border-cyan-500/30 px-4 py-1.5 rounded-xl text-xs font-bold">
                        ✓ تحديد الكل كمقروء ({{ $unreadCount }})
                    </button>
                </form>
            @endif

            @if($myNotifications->isEmpty())
                <p class="text-xs text-slate-500 text-center py-8">لا توجد إشعارات حالياً.</p>
            @else
                <div class="space-y-2.5">
                    @foreach($myNotifications as $notif)
                        <div class="p-4 rounded-xl border text-xs space-y-1 {{ $notif->is_read ? 'bg-slate-950/60 border-slate-800' : 'bg-slate-950 border-emerald-500/50' }}">
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-emerald-400">{{ $notif->title }}</span>
                                <span class="text-[11px] text-slate-500">{{ $notif->created_at?->diffForHumans() }}</span>
                            </div>
                            <div class="text-slate-300">{!! $notif->body !!}</div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

</main>

</body>
</html>
