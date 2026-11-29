@extends('layouts.panel')
@section('title', 'إدارة المستخدمين وتعبئة الرصيد - ECar')
@section('header', '👥 إدارة المستخدمين، تعبئة المحافظ، وصلاحيات المحطات')

@section('content')
@php
    $currentUser = auth()->user();
    $isSuperAdmin = $currentUser && (((int) $currentUser->getRawOriginal('is_admin') === 2) || in_array($currentUser->email, ['admin@ecar.com', 'ecarsy2030@gmail.com']));
@endphp

    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-4">

        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h3 class="font-bold text-sm text-white">قائمة المستخدمين وتعبئة الرصيد النقدي (ل.س)</h3>
                <p class="text-[11px] text-slate-400 mt-0.5">يمكن لمدير المحطة والمشرف العام إضافة الرصيد لحساب أي مستخدم مباشرة</p>
            </div>

            <div class="flex flex-wrap items-center gap-2.5">
                <input type="text" id="userSearchInput" onkeyup="filterUsersTable()" placeholder="🔍 ابحث بالاسم أو البريد أو الهاتف..."
                    class="bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-xs text-white focus:border-emerald-500 outline-none w-64">

                @if($isSuperAdmin)
                    <a href="{{ route('users.create') }}" class="bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-bold px-4 py-2 rounded-xl text-xs transition">
                        + إضافة مستخدم أو مدير جديد
                    </a>
                @endif
            </div>
        </div>

        <div class="overflow-x-auto">
            <table id="usersTable" class="w-full text-right text-xs">
                <thead class="bg-slate-950 text-slate-400 border-b border-slate-800">
                    <tr>
                        <th class="p-3">#</th>
                        <th class="p-3">الاسم الكامل</th>
                        <th class="p-3">البريد الإلكتروني / الهاتف</th>
                        <th class="p-3">الصلاحية والمحطة المسندة</th>
                        <th class="p-3">رصيد الحساب (ل.س)</th>
                        <th class="p-3">إضافة المال للمستخدم (تعبئة رصيد)</th>
                        <th class="p-3">عداد الغياب</th>
                        <th class="p-3">الحالة</th>
                        <th class="p-3">الإجراءات</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800">
                    @foreach($users as $u)
                        @php
                            $role = (int) $u->getRawOriginal('is_admin');
                            $walletBalance = $u->wallet_balance ?? (\App\Models\Wallet::where('user_id', $u->id)->value('balance') ?? 0);
                        @endphp
                        <tr class="hover:bg-slate-950/60 transition">
                            <td class="p-3 font-bold text-slate-400">#{{ $u->id }}</td>
                            <td class="p-3 font-bold text-white">{{ $u->full_name }}</td>
                            <td class="p-3">
                                <div class="text-slate-200">{{ $u->email }}</div>
                                <div class="text-slate-400 text-[11px]">{{ $u->phone ?? 'بدون هاتف' }}</div>
                            </td>
                            <td class="p-3">
                                @if($role === 2 || in_array($u->email, ['admin@ecar.com', 'ecarsy2030@gmail.com']))
                                    <span class="bg-indigo-500/20 text-indigo-300 border border-indigo-500/30 px-2.5 py-1 rounded-lg font-bold inline-block">
                                        👑 مشرف عام (كل المحطات)
                                    </span>
                                @elseif($role === 1)
                                    <div class="space-y-1">
                                        <span class="bg-amber-500/20 text-amber-300 border border-amber-500/30 px-2.5 py-1 rounded-lg font-bold inline-block">
                                            🛠️ مدير محطة
                                        </span>
                                        <div class="text-[11px] font-bold {{ $u->station_name ? 'text-cyan-400' : 'text-rose-400' }}">
                                            📍 {{ $u->station_name ?? 'لم يتم تحديد محطة بعد' }}
                                        </div>
                                    </div>
                                @else
                                    <span class="bg-slate-800 text-slate-300 px-2.5 py-1 rounded-lg inline-block">🚗 مستخدم عادي</span>
                                @endif
                            </td>

                            <td class="p-3">
                                <span class="bg-slate-950 border border-emerald-500/30 text-emerald-400 font-black px-3 py-1.5 rounded-xl inline-block">
                                    {{ number_format($walletBalance) }} ل.س
                                </span>
                            </td>

                            <!-- متاح لمدير المحطة وللسوبر أدمن -->
                            <td class="p-3">
                                <form method="POST" action="{{ route('manager.users.topup', $u->id) }}" class="flex items-center gap-1.5">
                                    @csrf
                                    <input type="number" name="amount" min="1000" step="500" required placeholder="المبلغ ل.س"
                                        class="w-28 bg-slate-950 border border-slate-700 rounded-lg px-2.5 py-1.5 text-xs text-white focus:border-emerald-500 outline-none">
                                    <button type="submit" class="bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black px-3 py-1.5 rounded-lg text-xs transition whitespace-nowrap shadow">
                                        ➕ إضافة رصيد
                                    </button>
                                </form>
                            </td>

                            <td class="p-3 font-bold {{ $u->no_show_count >= 3 ? 'text-rose-400' : 'text-emerald-400' }}">
                                {{ $u->no_show_count }} / 3
                            </td>
                            <td class="p-3">
                                <span class="px-2 py-1 rounded {{ $u->status === 'active' ? 'bg-emerald-500/15 text-emerald-300' : 'bg-rose-500/15 text-rose-300' }}">
                                    {{ $u->status }}
                                </span>
                            </td>
                            <td class="p-3 space-x-2 space-x-reverse whitespace-nowrap">
                                @if($isSuperAdmin)
                                    <a href="{{ route('users.edit', $u->id) }}" class="inline-block bg-slate-800 hover:bg-slate-700 text-slate-200 px-3 py-1.5 rounded-lg font-bold">
                                        تعديل / تعيين محطة
                                    </a>
                                @endif
                                @if($u->no_show_count > 0)
                                    <form method="POST" action="{{ route('manager.users.reset', $u->id) }}" class="inline-block">
                                        @csrf
                                        <button type="submit" class="bg-emerald-500/20 hover:bg-emerald-500/30 text-emerald-300 px-3 py-1.5 rounded-lg font-bold">
                                            تصفير الغياب
                                        </button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <script>
        function filterUsersTable() {
            const input = document.getElementById('userSearchInput').value.toLowerCase();
            const rows = document.querySelectorAll('#usersTable tbody tr');
            rows.forEach(row => {
                const text = row.innerText.toLowerCase();
                row.style.display = text.includes(input) ? '' : 'none';
            });
        }
    </script>
@endsection
