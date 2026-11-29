@extends('layouts.panel')
@section('title', 'إدارة جلسات الشحن - ECar')
@section('header', '⚡ إدارة جلسات الشحن وفترة السماح والمغادرة')

@section('content')
    <!-- تنبيهات المركبات التي وصلت إلى Target SOC -->
    @if(isset($needingStopSessions) && $needingStopSessions->count() > 0)
        <div class="bg-amber-950/60 border-2 border-amber-500 rounded-2xl p-5 space-y-3 mb-6">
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
                            <button type="submit" class="bg-amber-500 hover:bg-amber-400 text-slate-950 font-black px-3 py-2 rounded-lg transition">إيقاف الشحن الآن</button>
                        </form>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- جدول جميع جلسات الشحن -->
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 overflow-x-auto shadow-xl">
        <h3 class="font-bold text-sm text-white mb-4">سجل عمليات الشحن النشطة والمكتملة</h3>

        <table class="w-full text-right text-xs">
            <thead class="bg-slate-950 text-slate-400 border-b border-slate-800">
                <tr>
                    <th class="p-3">#</th>
                    <th class="p-3">المستخدم والشاحن</th>
                    <th class="p-3">نسبة الشحن (SOC)</th>
                    <th class="p-3">الطاقة والتكلفة</th>
                    <th class="p-3">نهاية فترة السماح (10د)</th>
                    <th class="p-3">الحالة</th>
                    <th class="p-3">التحكم بالجلسة</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-800">
                @forelse($sessions ?? [] as $ses)
                    <tr>
                        <td class="p-3 font-bold">#{{ $ses->id }}</td>
                        <td class="p-3">
                            <div class="font-bold text-white">{{ $ses->reservation->user->full_name ?? '' }}</div>
                            <div class="text-cyan-400 text-[11px]">{{ $ses->reservation->charger->code ?? '' }}</div>
                        </td>
                        <td class="p-3 font-bold text-emerald-400">{{ $ses->current_soc }}% / {{ $ses->target_soc }}%</td>
                        <td class="p-3">
                            <div>{{ $ses->energy_delivered_kwh }} kWh</div>
                            <div class="text-slate-400 text-[11px]">الإجمالي: {{ $ses->final_cost }} (غرامة: {{ $ses->overstay_fee_accrued }})</div>
                        </td>
                        <td class="p-3 text-slate-300">{{ $ses->grace_period_end_time ?? 'لم يتوقف بعد' }}</td>
                        <td class="p-3">
                            <span class="px-2.5 py-1 rounded-lg bg-slate-800 text-slate-200 font-bold">{{ $ses->charging_status }}</span>
                            @if($ses->vacated_at)
                                <span class="text-emerald-400 block mt-1 text-[11px]">✔ مغادر للمحطة</span>
                            @endif
                        </td>
                        <td class="p-3">
                            @if($ses->charging_status === 'InProgress')
                                <form method="POST" action="{{ route('manager.sessions.stop', $ses->id) }}">
                                    @csrf
                                    <input type="hidden" name="reason" value="ManagerStop">
                                    <button type="submit" class="bg-rose-500 hover:bg-rose-400 text-white font-bold px-3 py-1.5 rounded-xl transition">إيقاف الشحن وبدء السماح</button>
                                </form>
                            @elseif($ses->charging_status === 'Completed' && is_null($ses->vacated_at))
                                <form method="POST" action="{{ route('manager.sessions.departure', $ses->id) }}">
                                    @csrf
                                    <button type="submit" class="bg-indigo-500 hover:bg-indigo-400 text-white font-bold px-3 py-1.5 rounded-xl transition">تأكيد مغادرة السيارة</button>
                                </form>
                            @else
                                <span class="text-slate-500">مكتملة ({{ $ses->payment->status ?? 'بانتظار الدفع' }})</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="p-8 text-center text-slate-500 text-sm">
                            لا توجد جلسات شحن مسجلة حتى الآن.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
