@extends('layouts.panel')
@section('title', 'الأدوار والصلاحيات - ECar')
@section('header', '🛡️ إدارة الأدوار والصلاحيات (RBAC - Spatie Permission)')

@section('content')
<div class="grid lg:grid-cols-12 gap-6">
    <!-- إنشاء دور مخصص + إنشاء صلاحية جديدة -->
    <div class="lg:col-span-5 space-y-6">
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-4">
            <h3 class="font-bold text-sm text-emerald-400">➕ إنشاء دور مخصص جديد (FR-010)</h3>
            <form method="POST" action="{{ route('roles.store') }}" class="space-y-4 text-xs">
                @csrf
                <div>
                    <label class="block text-slate-300 mb-1 font-semibold">اسم الدور (بالإنجليزية مثل: finance-auditor)</label>
                    <input type="text" name="name" required placeholder="custom-role"
                        class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-white outline-none focus:border-emerald-500">
                </div>

                <div class="space-y-3 max-h-80 overflow-y-auto pr-1">
                    <div class="font-semibold text-slate-300">اختر الصلاحيات المرتبطة بالدور:</div>
                    @foreach($permissionsGrouped as $resource => $perms)
                        <div class="bg-slate-950 border border-slate-800 rounded-xl p-3 space-y-2">
                            <div class="font-bold text-cyan-400 uppercase text-[11px]">{{ $resource }}</div>
                            <div class="grid grid-cols-2 gap-1.5">
                                @foreach($perms as $perm)
                                    <label class="flex items-center gap-2 text-slate-300 cursor-pointer">
                                        <input type="checkbox" name="permissions[]" value="{{ $perm->name }}" class="rounded bg-slate-900 border-slate-700 text-emerald-500">
                                        <span>{{ $perm->name }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>

                <button type="submit" class="w-full bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black py-2.5 rounded-xl transition">
                    حفظ الدور المخصص ✓
                </button>
            </form>
        </div>

        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-3">
            <h3 class="font-bold text-sm text-indigo-400">🔑 إضافة صلاحية جديدة (FR-013)</h3>
            <form method="POST" action="{{ route('permissions.store') }}" class="flex gap-2 text-xs">
                @csrf
                <input type="text" name="name" required placeholder="مثال: invoices.export"
                    class="flex-1 bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-white outline-none focus:border-indigo-500">
                <button type="submit" class="bg-indigo-500 hover:bg-indigo-400 text-white font-bold px-4 py-2 rounded-xl">إضافة</button>
            </form>
        </div>
    </div>

    <!-- قائمة الأدوار وتعديل صلاحياتها -->
    <div class="lg:col-span-7 space-y-4">
        @foreach($roles as $role)
            @php
                $isFixed = in_array($role->name, $fixedRoles, true);
                $rolePerms = $role->permissions->pluck('name')->toArray();
            @endphp
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-3 text-xs">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-800 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="font-black text-sm text-white">{{ $role->name }}</span>
                        @if($isFixed)
                            <span class="bg-indigo-500/20 text-indigo-300 border border-indigo-500/30 px-2 py-0.5 rounded text-[10px] font-bold">دور أساسي ثابت</span>
                        @else
                            <span class="bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 px-2 py-0.5 rounded text-[10px] font-bold">دور مخصص</span>
                        @endif
                    </div>

                    <div class="flex items-center gap-2">
                        <button type="button" onclick="document.getElementById('edit-role-{{ $role->id }}').classList.toggle('hidden')"
                            class="bg-slate-800 hover:bg-slate-700 text-cyan-300 px-3 py-1.5 rounded-lg font-bold">
                            ✏️ تعديل الصلاحيات ({{ count($rolePerms) }})
                        </button>
                        @if(!$isFixed)
                            <form method="POST" action="{{ route('roles.destroy', $role->id) }}" onsubmit="return confirm('هل أنت متأكد من حذف هذا الدور؟');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="bg-rose-500/20 hover:bg-rose-600 text-rose-300 hover:text-white px-3 py-1.5 rounded-lg font-bold">حذف</button>
                            </form>
                        @endif
                    </div>
                </div>

                <div class="flex flex-wrap gap-1.5">
                    @forelse($rolePerms as $pName)
                        <span class="bg-slate-950 border border-slate-800 text-slate-300 px-2 py-0.5 rounded text-[11px]">{{ $pName }}</span>
                    @empty
                        <span class="text-slate-500">لا توجد صلاحيات مرتبطة.</span>
                    @endforelse
                </div>

                <form id="edit-role-{{ $role->id }}" method="POST" action="{{ route('roles.update', $role->id) }}" class="hidden pt-3 border-t border-slate-800 space-y-3">
                    @csrf
                    @method('PUT')
                    <div>
                        <label class="block text-slate-400 mb-1">اسم الدور</label>
                        <input type="text" name="name" value="{{ $role->name }}" {{ $isFixed ? 'readonly' : '' }}
                            class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white {{ $isFixed ? 'opacity-60' : '' }}">
                    </div>
                    <div class="grid sm:grid-cols-2 gap-2 max-h-60 overflow-y-auto">
                        @foreach($permissionsGrouped as $resource => $perms)
                            <div class="bg-slate-950 border border-slate-800 rounded-xl p-2.5 space-y-1">
                                <div class="font-bold text-amber-400 uppercase text-[10px]">{{ $resource }}</div>
                                @foreach($perms as $perm)
                                    <label class="flex items-center gap-1.5 text-slate-300">
                                        <input type="checkbox" name="permissions[]" value="{{ $perm->name }}" {{ in_array($perm->name, $rolePerms, true) ? 'checked' : '' }}>
                                        <span>{{ $perm->name }}</span>
                                    </label>
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                    <button type="submit" class="bg-cyan-500 hover:bg-cyan-400 text-slate-950 font-black px-5 py-2 rounded-xl">💾 حفظ التعديلات</button>
                </form>
            </div>
        @endforeach
    </div>
</div>
@endsection
