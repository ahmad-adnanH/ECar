@extends('layouts.panel')
@section('title', 'إضافة مستخدم أو مدير محطة - ECar')
@section('header', '➕ إضافة حساب جديد وتحديد الصلاحية والمحطة')

@section('content')
<div class="max-w-2xl mx-auto bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-5 shadow-xl">
    <div class="border-b border-slate-800 pb-3">
        <h3 class="font-bold text-sm text-white">بيانات الحساب الجديد (بواسطة السوبر أدمن)</h3>
        <p class="text-xs text-slate-400 mt-0.5">عند اختيار "مدير محطة"، يجب تحديد المحطة التي سيتولى إدارتها حصرياً</p>
    </div>

    <form method="POST" action="{{ route('users.store') }}" class="space-y-4 text-xs">
        @csrf

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label class="block text-slate-300 mb-1.5 font-semibold">الاسم الكامل</label>
                <input type="text" name="full_name" value="{{ old('full_name') }}" required
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-emerald-500">
            </div>

            <div>
                <label class="block text-slate-300 mb-1.5 font-semibold">رقم الهاتف</label>
                <input type="text" name="phone" value="{{ old('phone') }}" placeholder="09..."
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-emerald-500">
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label class="block text-slate-300 mb-1.5 font-semibold">البريد الإلكتروني</label>
                <input type="email" name="email" value="{{ old('email') }}" required
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-emerald-500">
            </div>

            <div>
                <label class="block text-slate-300 mb-1.5 font-semibold">كلمة المرور</label>
                <input type="password" name="password" required minlength="6"
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-emerald-500">
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 pt-2 border-t border-slate-800">
            <div>
                <label class="block text-slate-300 mb-1.5 font-semibold">نوع الصلاحية في النظام</label>
                <select name="role_type" id="roleSelect" onchange="toggleStationSelect()" required
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-emerald-500">
                    <option value="0" {{ old('role_type') == '0' ? 'selected' : '' }}>🚗 مستخدم عادي (سائق)</option>
                    <option value="1" {{ old('role_type') == '1' ? 'selected' : '' }}>🛠️ مدير محطة محددة</option>
                    <option value="2" {{ old('role_type') == '2' ? 'selected' : '' }}>👑 مشرف عام (Super Admin - جميع المحطات)</option>
                </select>
            </div>

            <div id="stationSelectWrapper" style="display: none;">
                <label class="block text-amber-400 mb-1.5 font-bold">📍 المحطة المخصصة لهذا المدير</label>
                <select name="station_id" id="stationSelectInput"
                    class="w-full bg-slate-950 border border-amber-500/50 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-amber-400">
                    <option value="">-- اختر المحطة التي سيديرها --</option>
                    @foreach($stations ?? \App\Models\Station::all() as $st)
                        <option value="{{ $st->id }}" {{ old('station_id') == $st->id ? 'selected' : '' }}>
                            {{ $st->name }} ({{ $st->city }})
                        </option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="flex items-center justify-end gap-3 pt-4">
            <a href="{{ route('users.page') }}" class="bg-slate-800 hover:bg-slate-700 text-slate-300 px-4 py-2.5 rounded-xl font-bold">إلغاء</a>
            <button type="submit" class="bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black px-6 py-2.5 rounded-xl transition">
                حفظ وإنشاء الحساب ✓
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
