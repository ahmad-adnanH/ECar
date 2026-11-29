<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>لوحة المشرف العام - Super Admin</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700;800&display=swap" rel="stylesheet">
    <style>body { font-family: 'Cairo', sans-serif; }</style>
</head>
<body class="bg-slate-950 text-slate-100 min-h-screen">

    <header class="bg-slate-900 border-b border-slate-800 sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 py-3.5 flex justify-between items-center">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-indigo-500 flex items-center justify-center text-white font-black text-xl">📊</div>
                <div>
                    <h1 class="font-bold text-lg text-white">لوحة تحكم المشرف العام (Super Admin)</h1>
                    <p class="text-xs text-slate-400">الإحصائيات العامة، إدارة المحطات والشواحن، والرد على تذاكر الدعم</p>
                </div>
            </div>
            <div class="flex gap-2">
                <a href="{{ route('user.portal') }}" class="text-xs bg-emerald-500/20 text-emerald-300 px-3 py-2 rounded-xl">بوابة المستخدم</a>
                <a href="{{ route('manager.dashboard') }}" class="text-xs bg-amber-500/20 text-amber-300 px-3 py-2 rounded-xl">لوحة مدير المحطة</a>
            </div>
        </div>
    </header>

    <main class="max-w-7xl mx-auto px-4 py-6 space-y-6">

        @if(session('success'))
            <div class="bg-emerald-950/80 border-r-4 border-emerald-500 text-emerald-200 p-4 rounded-xl text-sm font-semibold">
                ✓ {{ session('success') }}
            </div>
        @endif

        <!-- 1. بطاقات الإحصائيات العامة -->
        <section class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-3 text-center">
            <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
                <span class="text-xs text-slate-400 block">المستخدمون</span>
                <span class="text-xl font-black text-white">{{ $stats['users_count'] }}</span>
            </div>
            <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
                <span class="text-xs text-slate-400 block">المحطات</span>
                <span class="text-xl font-black text-emerald-400">{{ $stats['stations_count'] }}</span>
            </div>
            <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
                <span class="text-xs text-slate-400 block">الشواحن</span>
                <span class="text-xl font-black text-cyan-400">{{ $stats['chargers_count'] }}</span>
            </div>
            <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
                <span class="text-xs text-slate-400 block">الحجوزات</span>
                <span class="text-xl font-black text-amber-400">{{ $stats['reservations_count'] }}</span>
            </div>
            <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
                <span class="text-xs text-slate-400 block">جلسات نشطة</span>
                <span class="text-xl font-black text-purple-400">{{ $stats['active_sessions'] }}</span>
            </div>
            <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
                <span class="text-xs text-slate-400 block">الطاقة الكلية</span>
                <span class="text-xl font-black text-white">{{ $stats['total_energy'] }} kWh</span>
            </div>
            <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
                <span class="text-xs text-slate-400 block">الإيرادات المحصلة</span>
                <span class="text-xl font-black text-emerald-400">{{ $stats['total_revenue'] }} $</span>
            </div>
        </section>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">

            <!-- 2. إضافة محطة جديدة + إضافة شاحن جديد -->
            <section class="bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-5">
                <h2 class="text-base font-bold text-indigo-400">إضافة محطة شحن جديدة</h2>
                <form method="POST" action="{{ route('admin.stations.store') }}" class="grid grid-cols-2 gap-3 text-xs">
                    @csrf
                    <input name="name" type="text" placeholder="اسم المحطة" required class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5">
                    <input name="city" type="text" placeholder="المدينة" required class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5">
                    <input name="address" type="text" placeholder="العنوان التفصيلي" required class="col-span-2 bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5">
                    <input name="working_hours" type="text" value="24/7" placeholder="ساعات العمل" class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5">
                    <select name="status" class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5">
                        <option value="Active">Active</option>
                        <option value="Maintenance">Maintenance</option>
                        <option value="Inactive">Inactive</option>
                    </select>
                    <button type="submit" class="col-span-2 bg-indigo-600 hover:bg-indigo-500 text-white font-bold py-2.5 rounded-xl">حفظ المحطة</button>
                </form>

                <hr class="border-slate-800">

                <h2 class="text-base font-bold text-emerald-400">إضافة شاحن ومقبس جديد للمحطة</h2>
                <form method="POST" action="{{ route('admin.chargers.store') }}" class="grid grid-cols-2 gap-3 text-xs">
                    @csrf
                    <select name="station_id" required class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5">
                        @foreach($stations as $st)
                            <option value="{{ $st->id }}">{{ $st->name }}</option>
                        @endforeach
                    </select>
                    <input name="code" type="text" placeholder="كود الشاحن (مثال: DC-100-CCS)" required class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5">
                    <select name="type" class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5">
                        <option value="DC">DC</option>
                        <option value="AC">AC</option>
                    </select>
                    <input name="max_power_kw" type="number" placeholder="القدرة kW (مثلاً 100)" required class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5">
                    <select name="connector_type" class="col-span-2 bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5">
                        <option value="CCS2">CCS2</option>
                        <option value="Type 2">Type 2</option>
                        <option value="CHAdeMO">CHAdeMO</option>
                    </select>
                    <button type="submit" class="col-span-2 bg-emerald-600 hover:bg-emerald-500 text-white font-bold py-2.5 rounded-xl">+ إضافة الشاحن</button>
                </form>
            </section>

            <!-- 3. إدارة تذاكر الدعم الفني والرد عليها -->
            <section class="bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-4">
                <h2 class="text-base font-bold text-amber-400">تذاكر الدعم الفني والشكاوى</h2>
                <div class="space-y-3 max-h-[500px] overflow-y-auto pr-1 text-xs">
                    @forelse($reports as $rep)
                        <div class="bg-slate-950 border border-slate-800 p-4 rounded-xl space-y-2">
                            <div class="flex justify-between">
                                <span class="font-bold text-white">{{ $rep->user->full_name ?? 'مستخدم' }}</span>
                                <span class="px-2 py-0.5 rounded {{ $rep->status === 'replied' ? 'bg-emerald-500/20 text-emerald-400' : 'bg-amber-500/20 text-amber-400' }}">{{ $rep->status }}</span>
                            </div>
                            <p class="text-slate-300 bg-slate-900 p-2.5 rounded-lg">{{ $rep->message }}</p>
                            @if($rep->admin_reply)
                                <p class="text-emerald-400">رد الإدارة: {{ $rep->admin_reply }}</p>
                            @else
                                <form method="POST" action="{{ route('admin.reports.reply', $rep->id) }}" class="flex gap-2 pt-1">
                                    @csrf
                                    <input name="admin_reply" type="text" required placeholder="اكتب رد الإدارة..." class="flex-1 bg-slate-900 border border-slate-800 rounded-lg px-3 py-1.5">
                                    <button type="submit" class="bg-indigo-600 hover:bg-indigo-500 text-white font-bold px-3 py-1.5 rounded-lg">إرسال الرد</button>
                                </form>
                            @endif
                        </div>
                    @empty
                        <p class="text-slate-500">لا توجد تذاكر دعم حالياً.</p>
                    @endforelse
                </div>
            </section>
        </div>
    </main>
</body>
</html>
