@extends('layouts.panel')
@section('title', 'تعديل المستخدم وتحديد الدور والمحطة - ECar')
@section('header', '✏️ تعديل بيانات وصلاحيات المستخدم وتعيين الدور')

@section('content')
@php
    $selectedRole = old('role_name', $currentRoleName ?? 'ev-user');
    $rolePermissionsMap = collect($roles ?? [])->mapWithKeys(fn ($r) => [$r->name => $r->permissions])->toArray();
@endphp

<div class="max-w-2xl mx-auto bg-slate-900 border border-slate-800 rounded-2xl p-6 space-y-5 shadow-xl">
    <div class="border-b border-slate-800 pb-3">
        <h3 class="font-bold text-sm text-white">تعديل حساب: {{ $user->full_name }}</h3>
        <p class="text-xs text-slate-400 mt-0.5">عند تغيير الدور، يتم تحديث صلاحيات الحساب فوراً وفق صلاحيات الدور المختار في نظام RBAC</p>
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
                <label class="block text-slate-300 mb-1.5 font-semibold">الدور الوظيفي (RBAC Role)</label>
                <select name="role_name" id="roleSelect" onchange="updateRoleUI()" required
                    class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-cyan-500">
                    @foreach($roles as $role)
                        <option value="{{ $role->name }}" {{ $selectedRole === $role->name ? 'selected' : '' }}>
                            {{ $role->label }}
                        </option>
                    @endforeach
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

        <!-- معاينة حية للصلاحيات المرتبطة بالدور المختار -->
        <div class="bg-slate-950 border border-slate-800 rounded-xl p-4 space-y-2.5">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-bold text-cyan-400">🔐 الصلاحيات الفعلية لهذا الدور (<span id="rolePermCount">0</span>):</span>
                @if(\Illuminate\Support\Facades\Route::has('roles.page'))
                    <a href="{{ route('roles.page') }}" class="text-[11px] text-emerald-400 hover:underline font-semibold">تعديل صلاحيات الأدوار ←</a>
                @endif
            </div>
            <div id="rolePermissionsList" class="flex flex-wrap gap-1.5"></div>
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
    const rolePermissionsMap = @json($rolePermissionsMap);

    function updateRoleUI() {
        const role = document.getElementById('roleSelect').value;
        const wrapper = document.getElementById('stationSelectWrapper');
        const input = document.getElementById('stationSelectInput');

        if (role === 'station-manager') {
            wrapper.style.display = 'block';
            input.setAttribute('required', 'required');
        } else {
            wrapper.style.display = 'none';
            input.removeAttribute('required');
        }

        const perms = rolePermissionsMap[role] || [];
        const listEl = document.getElementById('rolePermissionsList');
        const countEl = document.getElementById('rolePermCount');

        countEl.textContent = perms.length;
        listEl.innerHTML = '';

        if (perms.length === 0) {
            const empty = document.createElement('span');
            empty.className = 'text-slate-500 text-[11px]';
            empty.textContent = 'لا توجد صلاحيات مضافة لهذا الدور حالياً.';
            listEl.appendChild(empty);
            return;
        }

        perms.forEach(function (perm) {
            const badge = document.createElement('span');
            badge.className = 'bg-slate-900 border border-slate-700 text-slate-200 px-2.5 py-1 rounded-lg text-[11px] font-mono';
            badge.textContent = perm;
            listEl.appendChild(badge);
        });
    }

    document.addEventListener('DOMContentLoaded', updateRoleUI);
</script>
@endsection
