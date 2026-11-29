@extends('layouts.panel')
@section('title', 'إدارة الحجوزات - ECar')
@section('header', '📅 سجل الحجوزات وتأكيد وصول المركبات')

@section('content')
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3 text-xs">
            <input type="text" id="resSearch" onkeyup="filterReservations()" placeholder="🔍 بحث باسم العميل أو المحطة أو الشاحن..."
                class="bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-white outline-none focus:border-emerald-500 w-72">
            <select id="resStatusFilter" onchange="filterReservations()" class="bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-white outline-none">
                <option value="">كل الحالات</option>
                <option value="Confirmed">Confirmed</option>
                <option value="Completed">Completed</option>
                <option value="Cancelled">Cancelled</option>
                <option value="NoShow">NoShow</option>
            </select>
        </div>

        <div class="overflow-x-auto">
            <table id="reservationsTable" class="w-full text-right text-xs">
                <thead class="bg-slate-950 text-slate-400 border-b border-slate-800">
                    <tr>
                        <th class="p-3">#</th>
                        <th class="p-3">العميل والسيارة</th>
                        <th class="p-3">المحطة والشاحن</th>
                        <th class="p-3">الموعد ومهلة الوصول (10د)</th>
                        <th class="p-3">SOC والطاقة</th>
                        <th class="p-3">الحالة</th>
                        <th class="p-3">إجراءات مدير المحطة</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800">
                    @foreach($reservations as $res)
                        <tr data-status="{{ $res->status }}">
                            <td class="p-3 font-bold">#{{ $res->id }}</td>
                            <td class="p-3">
                                <div class="font-bold text-white">{{ $res->user->full_name ?? '' }}</div>
                                <div class="text-slate-400">{{ $res->vehicle->manufacturer ?? '' }} {{ $res->vehicle->model ?? '' }}</div>
                            </td>
                            <td class="p-3">{{ $res->station->name ?? '' }}<br><span class="text-cyan-400">{{ $res->charger->code ?? '' }}</span></td>
                            <td class="p-3">
                                <div>{{ $res->date }} | {{ $res->start_time }}</div>
                                <div class="text-amber-400">مهلة الوصول: {{ $res->arrival_deadline }}</div>
                            </td>
                            <td class="p-3">{{ $res->current_soc_at_booking }}% ⬅ {{ $res->target_soc }}%<br>({{ $res->energy_required_kwh }} kWh)</td>
                            <td class="p-3"><span class="px-2 py-1 rounded bg-slate-800 font-bold">{{ $res->status }}</span></td>
                            <td class="p-3">
                                @if($res->status === 'Confirmed')
                                    <div class="flex flex-wrap gap-1.5">
                                        <form method="POST" action="{{ route('manager.reservations.start', $res->id) }}">
                                            @csrf
                                            <button type="submit" class="bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-bold px-2.5 py-1.5 rounded-lg">بدء الشحن</button>
                                        </form>
                                        <form method="POST" action="{{ route('manager.reservations.noshow', $res->id) }}">
                                            @csrf
                                            <input type="hidden" name="type" value="NoShow">
                                            <button type="submit" class="bg-rose-500/20 text-rose-300 border border-rose-500/30 px-2.5 py-1.5 rounded-lg">No-Show</button>
                                        </form>
                                        <form method="POST" action="{{ route('manager.reservations.noshow', $res->id) }}">
                                            @csrf
                                            <input type="hidden" name="type" value="LateArrival">
                                            <button type="submit" class="bg-amber-500/20 text-amber-300 border border-amber-500/30 px-2.5 py-1.5 rounded-lg">وصول متأخر</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.reservations.cancel', $res->id) }}" onsubmit="return confirm('تأكيد إلغاء هذا الحجز إدارياً؟');">
                                            @csrf
                                            <button type="submit" class="bg-slate-800 hover:bg-rose-600 text-slate-300 hover:text-white px-2.5 py-1.5 rounded-lg font-bold">إلغاء إداري</button>
                                        </form>
                                    </div>
                                @else
                                    <span class="text-slate-500">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <script>
        function filterReservations() {
            const q = document.getElementById('resSearch').value.toLowerCase();
            const status = document.getElementById('resStatusFilter').value;
            document.querySelectorAll('#reservationsTable tbody tr').forEach(row => {
                const matchText = row.innerText.toLowerCase().includes(q);
                const matchStatus = !status || row.dataset.status === status;
                row.style.display = (matchText && matchStatus) ? '' : 'none';
            });
        }
    </script>
@endsection
