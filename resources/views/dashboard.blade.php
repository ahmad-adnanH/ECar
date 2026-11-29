@extends('layouts.panel')
@section('title', 'الرئيسية - منصة ECar')
@section('header', 'لوحة الإحصائيات والمراقبة الفورية')

@section('content')
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <!-- بطاقات الإحصائيات -->
    <div class="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-7 gap-3">
        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
            <span class="text-[11px] text-slate-400">المستخدمون</span>
            <div class="text-2xl font-black text-white mt-1">{{ $stats['users_count'] }}</div>
        </div>
        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
            <span class="text-[11px] text-slate-400">المحطات</span>
            <div class="text-2xl font-black text-emerald-400 mt-1">{{ $stats['stations_count'] }}</div>
        </div>
        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
            <span class="text-[11px] text-slate-400">الشواحن</span>
            <div class="text-2xl font-black text-cyan-400 mt-1">{{ $stats['chargers_count'] }}</div>
        </div>
        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
            <span class="text-[11px] text-slate-400">الحجوزات</span>
            <div class="text-2xl font-black text-amber-400 mt-1">{{ $stats['reservations_count'] }}</div>
        </div>
        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
            <span class="text-[11px] text-slate-400">جلسات نشطة</span>
            <div class="text-2xl font-black text-indigo-400 mt-1">{{ $stats['active_sessions'] }}</div>
        </div>
        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
            <span class="text-[11px] text-slate-400">الطاقة (kWh)</span>
            <div class="text-xl font-black text-emerald-300 mt-1">{{ $stats['total_energy'] }}</div>
        </div>
        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
            <span class="text-[11px] text-slate-400">الإيرادات (ل.س)</span>
            <div class="text-xl font-black text-white mt-1">{{ number_format($stats['total_revenue']) }}</div>
        </div>
    </div>

    <!-- تنبيهات الوصول إلى Target SOC -->
    @if($needingStopSessions->count() > 0)
        <div class="bg-amber-950/60 border-2 border-amber-500 rounded-2xl p-5 space-y-3">
            <h3 class="text-sm font-black text-amber-300">🔔 تنبيه فوري: مركبات وصلت إلى نسبة الشحن المطلوبة (Target SOC) وتنتظر إيقاف الشحن:</h3>
            <div class="grid md:grid-cols-2 gap-3">
                @foreach($needingStopSessions as $ns)
                    <div class="bg-slate-900 p-3.5 rounded-xl border border-amber-500/40 flex items-center justify-between text-xs">
                        <div>
                            <div class="font-bold text-white">{{ $ns->reservation->user->full_name ?? '' }} — {{ $ns->reservation->vehicle->manufacturer ?? '' }}</div>
                            <div class="text-amber-300">الشاحن: {{ $ns->reservation->charger->code ?? '' }} | وصل إلى {{ $ns->current_soc }}%</div>
                        </div>
                        <form method="POST" action="{{ route('manager.sessions.stop', $ns->id) }}">
                            @csrf
                            <input type="hidden" name="reason" value="TargetReached">
                            <button type="submit" class="bg-amber-500 hover:bg-amber-400 text-slate-950 font-black px-3 py-2 rounded-lg">إيقاف الشحن الآن</button>
                        </form>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- المخططات البيانية التفاعلية الأربعة (SRS 7.21) -->
    <div class="grid lg:grid-cols-2 gap-5">
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
            <h3 class="font-bold text-xs text-cyan-400 mb-3">⚡ جلسات الشحن خلال آخر 7 أيام</h3>
            <div class="h-56"><canvas id="sessionsChart"></canvas></div>
        </div>
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
            <h3 class="font-bold text-xs text-emerald-400 mb-3">💰 الإيرادات اليومية المحصلة (ل.س)</h3>
            <div class="h-56"><canvas id="revenueChart"></canvas></div>
        </div>
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
            <h3 class="font-bold text-xs text-amber-400 mb-3">🔋 استهلاك الطاقة اليومي (kWh)</h3>
            <div class="h-56"><canvas id="energyChart"></canvas></div>
        </div>
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
            <h3 class="font-bold text-xs text-indigo-400 mb-3">🏆 المحطات الأكثر شعبية (حسب عدد الجلسات)</h3>
            <div class="h-56"><canvas id="popularStationsChart"></canvas></div>
        </div>
    </div>

    <!-- أحدث الحجوزات -->
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
        <div class="flex items-center justify-between mb-4">
            <h3 class="font-bold text-sm text-white">أحدث الحجوزات في النظام</h3>
            <a href="{{ route('reservations.page') }}" class="text-xs text-emerald-400 hover:underline">عرض كل الحجوزات ←</a>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-right text-xs">
                <thead class="bg-slate-950 text-slate-400">
                    <tr>
                        <th class="p-3">#</th>
                        <th class="p-3">المستخدم</th>
                        <th class="p-3">المحطة / الشاحن</th>
                        <th class="p-3">التاريخ والوقت</th>
                        <th class="p-3">الحالة</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800">
                    @foreach($recentReservations as $r)
                        <tr>
                            <td class="p-3 font-bold">#{{ $r->id }}</td>
                            <td class="p-3">{{ $r->user->full_name ?? '—' }}</td>
                            <td class="p-3">{{ $r->station->name ?? '' }} ({{ $r->charger->code ?? '' }})</td>
                            <td class="p-3">{{ $r->date }} | {{ $r->start_time }}</td>
                            <td class="p-3"><span class="px-2 py-0.5 rounded bg-slate-800">{{ $r->status }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <script>
        fetch("{{ route('dashboard.charts') }}")
            .then(res => res.json())
            .then(data => {
                const commonOptions = {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: {
                        x: { ticks: { color: '#94a3b8', font: { size: 10 } }, grid: { color: '#1e293b' } },
                        y: { beginAtZero: true, ticks: { color: '#94a3b8', font: { size: 10 } }, grid: { color: '#1e293b' } }
                    }
                };

                new Chart(document.getElementById('sessionsChart'), {
                    type: 'bar',
                    data: {
                        labels: data.labels,
                        datasets: [{ label: 'الجلسات', data: data.sessions, backgroundColor: '#06b6d4', borderRadius: 6 }]
                    },
                    options: commonOptions
                });

                new Chart(document.getElementById('revenueChart'), {
                    type: 'line',
                    data: {
                        labels: data.labels,
                        datasets: [{ label: 'الإيرادات', data: data.revenue, borderColor: '#10b981', backgroundColor: 'rgba(16,185,129,0.15)', fill: true, tension: 0.3 }]
                    },
                    options: commonOptions
                });

                new Chart(document.getElementById('energyChart'), {
                    type: 'line',
                    data: {
                        labels: data.labels,
                        datasets: [{ label: 'الطاقة kWh', data: data.energy, borderColor: '#f59e0b', backgroundColor: 'rgba(245,158,11,0.15)', fill: true, tension: 0.3 }]
                    },
                    options: commonOptions
                });

                new Chart(document.getElementById('popularStationsChart'), {
                    type: 'doughnut',
                    data: {
                        labels: data.popular_stations.map(s => s.name),
                        datasets: [{
                            data: data.popular_stations.map(s => s.sessions),
                            backgroundColor: ['#10b981', '#06b6d4', '#6366f1', '#f59e0b', '#ec4899'],
                            borderColor: '#0f172a',
                            borderWidth: 2
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: { legend: { position: 'bottom', labels: { color: '#cbd5e1', font: { size: 11 } } } }
                    }
                });
            });
    </script>
@endsection
