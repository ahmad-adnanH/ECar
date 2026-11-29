@extends('layouts.panel')
@section('title', 'التقارير والإحصائيات الشاملة - ECar')
@section('header', '📊 مركز التقارير والإحصائيات الإدارية (Reports & Analytics)')

@section('content')
<div class="space-y-6">

    <!-- بطاقة إدارة تسعير الطاقة وغرامة التأخير (تظهر للمشرف العام فقط - FR-072 -> FR-074) -->
    @if(auth()->user() && (((int) auth()->user()->getRawOriginal('is_admin') === 2) || in_array(auth()->user()->email, ['admin@ecar.com', 'ecarsy2030@gmail.com'])))
        <div class="bg-slate-900 border border-indigo-500/30 rounded-2xl p-5 shadow-xl">
            <h3 class="font-bold text-xs text-indigo-300 mb-3">⚙️ إدارة تسعير الطاقة وغرامة التأخير (Pricing Management - FR-072)</h3>
            <form method="POST" action="{{ route('pricing.update') }}" class="grid grid-cols-1 md:grid-cols-4 gap-3 text-xs items-end">
                @csrf
                <div>
                    <label class="block text-slate-400 mb-1 font-semibold">سعر كيلوواط الشحن العادي AC (ل.س)</label>
                    <input type="number" name="ac_price_syp" value="{{ $pricing->ac_price_syp ?? 2500 }}" required
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5 text-white outline-none focus:border-indigo-500">
                </div>
                <div>
                    <label class="block text-slate-400 mb-1 font-semibold">سعر كيلوواط الشحن السريع DC (ل.س)</label>
                    <input type="number" name="dc_price_syp" value="{{ $pricing->dc_price_syp ?? 4000 }}" required
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5 text-white outline-none focus:border-indigo-500">
                </div>
                <div>
                    <label class="block text-slate-400 mb-1 font-semibold">غرامة التأخير لكل 5 دقائق (ل.س)</label>
                    <input type="number" name="overstay_fee_syp" value="{{ $pricing->overstay_fee_syp ?? 5000 }}" required
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5 text-white outline-none focus:border-indigo-500">
                </div>
                <button type="submit" class="bg-indigo-500 hover:bg-indigo-400 text-white font-black py-2.5 rounded-xl transition">
                    💾 تحديث الأسعار المعتمدة
                </button>
            </form>
        </div>
    @endif

    <!-- شريط الفلترة حسب التاريخ والمحطة والترتيب (Filtering, Date Range & Basic Sorting) -->
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 shadow-xl">
        <form method="GET" action="{{ route('reports.page') }}" class="grid grid-cols-1 md:grid-cols-5 gap-3 text-xs items-end">
            <div>
                <label class="block text-slate-400 mb-1 font-semibold">من تاريخ (From Date)</label>
                <input type="date" name="from_date" value="{{ $fromDate }}"
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5 text-white outline-none focus:border-emerald-500">
            </div>

            <div>
                <label class="block text-slate-400 mb-1 font-semibold">إلى تاريخ (To Date)</label>
                <input type="date" name="to_date" value="{{ $toDate }}"
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5 text-white outline-none focus:border-emerald-500">
            </div>

            <div>
                <label class="block text-slate-400 mb-1 font-semibold">المحطة (Station)</label>
                <select name="station_id" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5 text-white outline-none focus:border-emerald-500">
                    @if($stationsList->count() > 1)
                        <option value="">جميع المحطات</option>
                    @endif
                    @foreach($stationsList as $st)
                        <option value="{{ $st->id }}" {{ $selectedStationId == $st->id ? 'selected' : '' }}>
                            {{ $st->name }} ({{ $st->city }})
                        </option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="block text-slate-400 mb-1 font-semibold">ترتيب النتائج (Sort By)</label>
                <select name="sort_by" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2.5 text-white outline-none focus:border-emerald-500">
                    <option value="latest" {{ $sortBy === 'latest' ? 'selected' : '' }}>الأحدث أولاً</option>
                    <option value="oldest" {{ $sortBy === 'oldest' ? 'selected' : '' }}>الأقدم أولاً</option>
                    <option value="highest_cost" {{ $sortBy === 'highest_cost' ? 'selected' : '' }}>الأعلى تكلفة وإيراداً</option>
                    <option value="highest_energy" {{ $sortBy === 'highest_energy' ? 'selected' : '' }}>الأعلى استهلاكاً للطاقة (kWh)</option>
                </select>
            </div>

            <div class="flex items-center gap-2">
                <button type="submit" class="flex-1 bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black py-2.5 rounded-xl transition">
                    🔍 تصفية التقارير
                </button>
                <button type="button" onclick="window.print()" class="bg-slate-800 hover:bg-slate-700 text-slate-200 font-bold px-3.5 py-2.5 rounded-xl transition">
                    🖨️ طباعة
                </button>
            </div>
        </form>
    </div>

    <!-- بطاقات الإحصائيات العامة (Dashboard Statistics) -->
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4 text-xs">
        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl space-y-1">
            <div class="text-slate-400">إجمالي الإيرادات المحصلة (Revenue)</div>
            <div class="text-xl font-black text-emerald-400">{{ number_format($summary['paid_revenue_syp']) }} ل.س</div>
            <div class="text-[11px] text-slate-400">
                محفظة: {{ number_format($summary['wallet_revenue_syp']) }} | كاش: {{ number_format($summary['cash_revenue_syp']) }} ل.س
            </div>
        </div>

        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl space-y-1">
            <div class="text-slate-400">إجمالي الطاقة المستهلكة (Energy)</div>
            <div class="text-xl font-black text-cyan-400">{{ $summary['total_energy_kwh'] }} kWh</div>
            <div class="text-[11px] text-slate-400">عبر {{ $summary['sessions_count'] }} جلسة شحن</div>
        </div>

        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl space-y-1">
            <div class="text-slate-400">الحجوزات والمحطات</div>
            <div class="text-xl font-black text-amber-400">{{ $summary['reservations_count'] }} حجز</div>
            <div class="text-[11px] text-slate-400">المحطات: {{ $summary['total_stations'] }} | الشواحن المتاحة: {{ $summary['active_chargers'] }}</div>
        </div>

        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl space-y-1">
            <div class="text-slate-400">المستخدمون المسجلون (Users)</div>
            <div class="text-xl font-black text-white">{{ $summary['total_users'] }} مستخدم</div>
            <div class="text-[11px] text-emerald-400">الحسابات النشطة: {{ $summary['active_users'] }}</div>
        </div>
    </div>

    <!-- أزرار التبديل بين التقارير الثمانية المعتمدة (ADM-038 -> ADM-045) -->
    <div class="flex flex-wrap gap-2 text-xs font-bold border-b border-slate-800 pb-3">
        <button type="button" onclick="showReportTab('tab-popular', this)" class="rep-btn bg-emerald-500 text-slate-950 font-black px-4 py-2 rounded-xl">
            🏆 تقرير أداء وشعبية المحطات (ADM-039 / ADM-045)
        </button>
        <button type="button" onclick="showReportTab('tab-sessions', this)" class="rep-btn bg-slate-900 text-slate-300 border border-slate-800 px-4 py-2 rounded-xl">
            ⚡ تقرير جلسات الشحن والطاقة (ADM-040 / ADM-044)
        </button>
        <button type="button" onclick="showReportTab('tab-payments', this)" class="rep-btn bg-slate-900 text-slate-300 border border-slate-800 px-4 py-2 rounded-xl">
            💳 تقرير المدفوعات والإيرادات (ADM-042 / ADM-043)
        </button>
        <button type="button" onclick="showReportTab('tab-reservations', this)" class="rep-btn bg-slate-900 text-slate-300 border border-slate-800 px-4 py-2 rounded-xl">
            📅 تقرير الحجوزات (ADM-041)
        </button>
        <button type="button" onclick="showReportTab('tab-users', this)" class="rep-btn bg-slate-900 text-slate-300 border border-slate-800 px-4 py-2 rounded-xl">
            👥 تقرير المستخدمين والمحافظ (ADM-038)
        </button>
    </div>

    <!-- 1. تقرير المحطات والمحطات الأكثر شعبية (ADM-039 & ADM-045) -->
    <div id="tab-popular" class="rep-panel bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-4">
        <h3 class="font-bold text-sm text-white">🏆 تقرير المحطات الأكثر شعبية واستهلاكاً للطاقة والإيرادات</h3>
        <div class="overflow-x-auto">
            <table class="w-full text-right text-xs">
                <thead class="bg-slate-950 text-slate-400 border-b border-slate-800">
                    <tr>
                        <th class="p-3">الترتيب</th>
                        <th class="p-3">اسم المحطة والمدينة</th>
                        <th class="p-3">الشواحن المتاحة</th>
                        <th class="p-3">عدد الحجوزات</th>
                        <th class="p-3">عدد الجلسات</th>
                        <th class="p-3">الطاقة المباعة (kWh)</th>
                        <th class="p-3">إجمالي الإيرادات (ل.س)</th>
                        <th class="p-3">متوسط التقييم</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800">
                    @foreach($popularStationsReport as $idx => $st)
                        <tr class="hover:bg-slate-950/50">
                            <td class="p-3 font-black text-emerald-400">#{{ $idx + 1 }}</td>
                            <td class="p-3 font-bold text-white">{{ $st->name }} <span class="text-slate-400">({{ $st->city }})</span></td>
                            <td class="p-3">{{ $st->active_chargers_count }} / {{ $st->total_chargers_count }}</td>
                            <td class="p-3 font-bold">{{ $st->report_reservations_count }}</td>
                            <td class="p-3 font-bold text-cyan-400">{{ $st->report_sessions_count }}</td>
                            <td class="p-3 font-bold text-emerald-400">{{ $st->report_total_energy }} kWh</td>
                            <td class="p-3 font-black text-amber-400">{{ number_format($st->report_total_revenue) }} ل.س</td>
                            <td class="p-3 text-amber-300 font-bold">⭐ {{ $st->report_avg_rating > 0 ? $st->report_avg_rating . '/5' : 'لا يوجد' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <!-- 2. تقرير جلسات الشحن واستهلاك الطاقة (ADM-040 & ADM-044) -->
    <div id="tab-sessions" class="rep-panel hidden bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-4">
        <h3 class="font-bold text-sm text-white">⚡ تقرير جلسات الشحن واستهلاك الطاقة ({{ $sessionsReport->count() }} جلسة)</h3>
        <div class="overflow-x-auto">
            <table class="w-full text-right text-xs">
                <thead class="bg-slate-950 text-slate-400 border-b border-slate-800">
                    <tr>
                        <th class="p-3">#</th>
                        <th class="p-3">المستخدم والمركبة</th>
                        <th class="p-3">المحطة والشاحن</th>
                        <th class="p-3">نسبة الشحن (SOC)</th>
                        <th class="p-3">الطاقة المستهلكة</th>
                        <th class="p-3">رسوم التأخير</th>
                        <th class="p-3">التكلفة النهائية</th>
                        <th class="p-3">سبب وحالة الجلسة</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800">
                    @foreach($sessionsReport as $s)
                        <tr>
                            <td class="p-3 font-bold">#{{ $s->id }}</td>
                            <td class="p-3">
                                <div class="font-bold text-white">{{ $s->reservation->user->full_name ?? '-' }}</div>
                                <div class="text-slate-400 text-[11px]">{{ $s->reservation->vehicle->manufacturer ?? '' }} {{ $s->reservation->vehicle->model ?? '' }}</div>
                            </td>
                            <td class="p-3">{{ $s->reservation->station->name ?? '-' }} ({{ $s->reservation->charger->code ?? '-' }})</td>
                            <td class="p-3">{{ $s->reservation->current_soc_at_booking ?? 0 }}% ← <b class="text-emerald-400">{{ $s->current_soc }}%</b></td>
                            <td class="p-3 font-bold text-cyan-400">{{ $s->energy_delivered_kwh }} kWh</td>
                            <td class="p-3 text-rose-400">{{ number_format($s->overstay_fee_accrued) }} ل.س</td>
                            <td class="p-3 font-black text-emerald-400">{{ number_format($s->final_cost) }} ل.س</td>
                            <td class="p-3">{{ $s->charging_status }} ({{ $s->session_end_reason ?? '-' }})</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <!-- 3. تقرير المدفوعات والإيرادات (ADM-042 & ADM-043) -->
    <div id="tab-payments" class="rep-panel hidden bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-4">
        <h3 class="font-bold text-sm text-white">💳 تقرير المدفوعات والإيرادات المالية ({{ $paymentsReport->count() }} عملية)</h3>
        <div class="overflow-x-auto">
            <table class="w-full text-right text-xs">
                <thead class="bg-slate-950 text-slate-400 border-b border-slate-800">
                    <tr>
                        <th class="p-3">#</th>
                        <th class="p-3">رقم الجلسة</th>
                        <th class="p-3">السائق</th>
                        <th class="p-3">تكلفة الطاقة</th>
                        <th class="p-3">غرامة التأخير</th>
                        <th class="p-3">الإجمالي</th>
                        <th class="p-3">طريقة الدفع</th>
                        <th class="p-3">الحالة</th>
                        <th class="p-3">تاريخ السداد</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800">
                    @foreach($paymentsReport as $pay)
                        <tr>
                            <td class="p-3 font-bold">#{{ $pay->id }}</td>
                            <td class="p-3">جلسة #{{ $pay->session_id }}</td>
                            <td class="p-3 font-bold text-white">{{ $pay->user->full_name ?? '-' }}</td>
                            <td class="p-3">{{ number_format($pay->energy_cost) }} ل.س</td>
                            <td class="p-3 text-rose-400">{{ number_format($pay->overstay_fee) }} ل.س</td>
                            <td class="p-3 font-black text-emerald-400">{{ number_format($pay->total_amount) }} ل.س</td>
                            <td class="p-3 font-bold">{{ $pay->payment_method === 'Wallet' ? '💳 محفظة إلكترونية' : '💵 كاش' }}</td>
                            <td class="p-3">
                                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold {{ $pay->status === 'Paid' ? 'bg-emerald-500/20 text-emerald-300' : 'bg-amber-500/20 text-amber-300' }}">
                                    {{ $pay->status }}
                                </span>
                            </td>
                            <td class="p-3 text-slate-400">{{ $pay->paid_at ?? '-' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <!-- 4. تقرير الحجوزات (ADM-041) -->
    <div id="tab-reservations" class="rep-panel hidden bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-4">
        <h3 class="font-bold text-sm text-white">📅 تقرير الحجوزات ({{ $reservationsReport->count() }} حجز)</h3>
        <div class="overflow-x-auto">
            <table class="w-full text-right text-xs">
                <thead class="bg-slate-950 text-slate-400 border-b border-slate-800">
                    <tr>
                        <th class="p-3">#</th>
                        <th class="p-3">السائق</th>
                        <th class="p-3">المحطة والشاحن</th>
                        <th class="p-3">التاريخ والوقت</th>
                        <th class="p-3">الطاقة والمدة المقدرة</th>
                        <th class="p-3">الحالة وسبب الإلغاء</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800">
                    @foreach($reservationsReport as $r)
                        <tr>
                            <td class="p-3 font-bold">#{{ $r->id }}</td>
                            <td class="p-3 font-bold text-white">{{ $r->user->full_name ?? '-' }}</td>
                            <td class="p-3">{{ $r->station->name ?? '-' }} ({{ $r->charger->code ?? '-' }})</td>
                            <td class="p-3">{{ $r->date }} | {{ $r->start_time }}</td>
                            <td class="p-3">{{ $r->energy_required_kwh }} kWh ({{ $r->estimated_duration_min }} د)</td>
                            <td class="p-3 font-bold">{{ $r->status }} {{ $r->cancellation_reason ? '(' . $r->cancellation_reason . ')' : '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <!-- 5. تقرير المستخدمين (ADM-038) -->
    <div id="tab-users" class="rep-panel hidden bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-4">
        <h3 class="font-bold text-sm text-white">👥 تقرير المستخدمين وأرصدة المحافظ ({{ $usersReport->count() }} مستخدم)</h3>
        <div class="overflow-x-auto">
            <table class="w-full text-right text-xs">
                <thead class="bg-slate-950 text-slate-400 border-b border-slate-800">
                    <tr>
                        <th class="p-3">#</th>
                        <th class="p-3">الاسم والبريد</th>
                        <th class="p-3">عدد جلسات الشحن</th>
                        <th class="p-3">إجمالي المدفوعات</th>
                        <th class="p-3">رصيد المحفظة الحالي</th>
                        <th class="p-3">عداد الغياب</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800">
                    @foreach($usersReport as $u)
                        <tr>
                            <td class="p-3 font-bold">#{{ $u->id }}</td>
                            <td class="p-3">
                                <div class="font-bold text-white">{{ $u->full_name }}</div>
                                <div class="text-slate-400 text-[11px]">{{ $u->email }}</div>
                            </td>
                            <td class="p-3 font-bold text-cyan-400">{{ $u->total_sessions }}</td>
                            <td class="p-3 font-bold text-emerald-400">{{ number_format($u->total_paid) }} ل.س</td>
                            <td class="p-3 font-black text-white">{{ number_format($u->wallet_balance) }} ل.س</td>
                            <td class="p-3 font-bold {{ $u->no_show_count >= 3 ? 'text-rose-400' : 'text-slate-300' }}">{{ $u->no_show_count }}/3</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

</div>

<script>
    function showReportTab(tabId, btn) {
        document.querySelectorAll('.rep-panel').forEach(p => p.classList.add('hidden'));
        document.querySelectorAll('.rep-btn').forEach(b => {
            b.className = 'rep-btn bg-slate-900 text-slate-300 border border-slate-800 px-4 py-2 rounded-xl';
        });
        document.getElementById(tabId).classList.remove('hidden');
        btn.className = 'rep-btn bg-emerald-500 text-slate-950 font-black px-4 py-2 rounded-xl';
    }
</script>
@endsection
