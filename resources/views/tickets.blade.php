@extends('layouts.panel')
@section('title', 'تذاكر الدعم - ECar')
@section('header', '🎫 شكاوى المستخدمين وإدارة تذاكر الدعم الفني')

@section('content')
    @php
        $staffMembers = \App\Models\User::where('is_admin', '>=', 1)->orderBy('full_name')->get();
    @endphp

    <div class="space-y-4">
        @forelse($reports as $rep)
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-3 text-xs">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-800 pb-2.5">
                    <div class="space-y-0.5">
                        <span class="font-bold text-white">#{{ $rep->id }} — من: {{ $rep->user->full_name ?? 'مستخدم' }} ({{ $rep->user->email ?? '' }})</span>
                        <div class="text-[11px] text-cyan-400">
                            التصنيف: <b>{{ $rep->category ?? 'Other' }}</b>
                            @if($rep->assignee)
                                | مُسندة إلى: <b class="text-emerald-400">{{ $rep->assignee->full_name }}</b>
                            @endif
                        </div>
                    </div>
                    <span class="px-3 py-1 rounded-lg bg-slate-800 text-amber-400 font-bold">{{ $rep->status }}</span>
                </div>

                <p class="text-slate-200 bg-slate-950 p-3.5 rounded-xl border border-slate-800">{{ $rep->message }}</p>

                @if($rep->admin_reply)
                    <div class="text-emerald-300 bg-emerald-950/30 p-3 rounded-xl border border-emerald-500/30">
                        <b>رد الإدارة السابق:</b> {{ $rep->admin_reply }}
                    </div>
                @endif

                <form method="POST" action="{{ route('admin.tickets.update', $rep->id) }}" class="grid grid-cols-1 md:grid-cols-12 gap-2.5 pt-2 border-t border-slate-800">
                    @csrf
                    @method('PUT')
                    <div class="md:col-span-3">
                        <select name="status" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                            <option value="Open" {{ in_array($rep->status, ['Open', 'pending']) ? 'selected' : '' }}>Open (مفتوحة)</option>
                            <option value="In Progress" {{ $rep->status === 'In Progress' ? 'selected' : '' }}>In Progress (قيد المعالجة)</option>
                            <option value="Resolved" {{ in_array($rep->status, ['Resolved', 'replied']) ? 'selected' : '' }}>Resolved (تم الحل)</option>
                            <option value="Closed" {{ $rep->status === 'Closed' ? 'selected' : '' }}>Closed (مغلقة)</option>
                        </select>
                    </div>
                    <div class="md:col-span-3">
                        <select name="assigned_to" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                            <option value="">-- توزيع على موظف --</option>
                            @foreach($staffMembers as $staff)
                                <option value="{{ $staff->id }}" {{ (int) $rep->assigned_to === (int) $staff->id ? 'selected' : '' }}>
                                    {{ $staff->full_name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="md:col-span-4">
                        <input type="text" name="admin_reply" value="{{ $rep->admin_reply }}" placeholder="اكتب الرد أو تحديث الحالة للمستخدم..."
                            class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white outline-none focus:border-emerald-500">
                    </div>
                    <div class="md:col-span-2">
                        <button type="submit" class="w-full bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black py-2 rounded-xl transition">
                            حفظ وتحديث
                        </button>
                    </div>
                </form>
            </div>
        @empty
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-8 text-center text-slate-500 text-sm">
                لا توجد تذاكر دعم حالياً.
            </div>
        @endforelse
    </div>
@endsection
