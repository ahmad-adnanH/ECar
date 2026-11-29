@extends('layouts.panel')
@section('title', 'تعديل المستخدم وتحديد المحطة - ECar')
@section('header', '✏️ تعديل بيانات وصلاحيات المستخدم وتعيين المحطة')

@section('content')
@php
    $currentRole = (int) old('role_type', $user->getRawOriginal('is_admin'));
@endphp
<div class="max-w-2xl mx-auto bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-5 shadow-xl">
    <div class="border-b border-slate-800 pb-3">
        <h3 class="font-bold text-sm text-white">تعديل حساب: {{ $user->full_name }}</h3>
        <p class="text-xs text-slate-400 mt-0.5">يمكن للمشرف العام تعديل بيانات الحساب، تغيير كلمة المرور، أو تغيير المحطة المسندة لمدير المحطة</p>
    </div>

    <form method="POST" action="{{ route('users.update', $user->id) }}" class="space-y-4 text-xs">
        @csrf
        @method('PUT')

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label class="block text-slate-300 mb-1.5 font-semibold">الاسم الكامل</label>
                <input type="text" name="full_name" value="{{ old('full_name', $user->full_name) }}" required
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-cyan-500">
            </div>

            <div>
                <label class="block text-slate-300 mb-1.5 font-semibold">رقم الهاتف</label>
                <input type="text" name="phone" value="{{ old('phone', $user->phone) }}"
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-cyan-500">
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label class="block text-slate-300 mb-1.5 font-semibold">البريد الإلكتروني</label>
                <input type="email" name="email" value="{{ old('email', $user->email) }}" required
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-cyan-500">
            </div>

            <div>
                <label class="block text-slate-300 mb-1.5 font-semibold">حالة الحساب</label>
                <select name="status" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-cyan-500">
                    <option value="active" {{ old('status', $user->status) === 'active' ? 'selected' : '' }}>نشط (active)</option>
                    <option value="suspended" {{ old('status', $user->status) === 'suspended' ? 'selected' : '' }}>موقوف (suspended)</option>
                </select>
            </div>
        </div>

        <!-- حقل تغيير كلمة المرور (اختياري) -->
        <div>
            <label class="block text-emerald-400 mb-1.5 font-semibold">🔑 كلمة المرور الجديدة (اختياري — اتركها فارغة للاحتفاظ بالحالية)</label>
            <input type="password" name="password" minlength="6" placeholder="أدخل كلمة مرور جديدة من 6 محارف على الأقل لتغييرها..."
                class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-emerald-500">
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 pt-2 border-t border-slate-800">
            <div>
                <label class="block text-slate-300 mb-1.5 font-semibold">نوع الصلاحية</label>
                <select name="role_type" id="roleSelect" onchange="toggleStationSelect()" required
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-cyan-500">
                    <option value="0" {{ $currentRole === 0 ? 'selected' : '' }}>🚗 مستخدم عادي (سائق)</option>
                    <option value="1" {{ $currentRole === 1 ? 'selected' : '' }}>🛠️ مدير محطة محددة</option>
                    <option value="2" {{ $currentRole === 2 ? 'selected' : '' }}>👑 مشرف عام (Super Admin)</option>
                </select>
            </div>

            <div id="stationSelectWrapper" style="display: none;">
                <label class="block text-amber-400 mb-1.5 font-bold">📍 المحطة التي يديرها</label>
                <select name="station_id" id="stationSelectInput"
                    class="w-full bg-slate-950 border border-amber-500/50 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-amber-400">
                    <option value="">-- اختر المحطة المخصصة له --</option>
                    @foreach($stations ?? \App\Models\Station::all() as $st)
                        <option value="{{ $st->id }}" {{ old('station_id', $user->station_id) == $st->id ? 'selected' : '' }}>
                            {{ $st->name }} ({{ $st->city }})
                        </option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="flex items-center justify-end gap-3 pt-4">
            <a href="{{ route('users.page') }}" class="bg-slate-800 hover:bg-slate-700 text-slate-300 px-4 py-2.5 rounded-xl font-bold">رجوع</a>
            <button type="submit" class="bg-cyan-500 hover:bg-cyan-400 text-slate-950 font-black px-6 py-2.5 rounded-xl transition">
                💾 حفظ التعديلات
            </button>
        </div>
    </form>
</div>

<script>
    function toggleStationSelect() {
        const role = document.getElementById('roleSelect').value;
        const wrapper = document.getElementById('stationSelectWrapper');
        const input = document.getElementById('stationSelectInput');
        if (role === '1') {
            wrapper.style.display = 'block';
            input.setAttribute('required', 'required');
        } else {
            wrapper.style.display = 'none';
            input.removeAttribute('required');
            input.value = '';
        }
    }
    document.addEventListener('DOMContentLoaded', toggleStationSelect);
</script>
@endsection
