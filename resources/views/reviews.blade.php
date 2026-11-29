@extends('layouts.panel')
@section('title', 'تقييمات المحطات - ECar')
@section('header', '⭐ تقييمات ومراجعات السائقين للمحطات (FR-100)')

@section('content')
<div class="space-y-5">
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-4">
        <form method="GET" action="{{ route('reviews.page') }}" class="flex flex-wrap items-end gap-3 text-xs">
            <div>
                <label class="block text-slate-400 mb-1">فلترة حسب المحطة</label>
                <select name="station_id" class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                    @if($stations->count() > 1)
                        <option value="">جميع المحطات</option>
                    @endif
                    @foreach($stations as $st)
                        <option value="{{ $st->id }}" {{ request('station_id') == $st->id ? 'selected' : '' }}>{{ $st->name }} ({{ $st->city }})</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="bg-emerald-500 text-slate-950 font-black px-5 py-2 rounded-xl">عرض</button>
        </form>
    </div>

    <div class="grid md:grid-cols-2 gap-4">
        @forelse($reviews as $rev)
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-2 text-xs">
                <div class="flex items-center justify-between">
                    <span class="font-bold text-white">{{ $rev->user->full_name ?? 'مستخدم' }}</span>
                    <span class="text-amber-400 font-black text-sm">{{ $rev->rating }} / 5 ⭐</span>
                </div>
                <div class="text-cyan-400 font-semibold">📍 {{ $rev->station->name ?? '-' }} ({{ $rev->station->city ?? '' }})</div>
                <p class="bg-slate-950 border border-slate-800 p-3 rounded-xl text-slate-300">{{ $rev->comment ?: 'بدون تعليق نصي.' }}</p>
                <div class="text-[11px] text-slate-500">{{ $rev->created_at }}</div>
            </div>
        @empty
            <div class="col-span-full bg-slate-900 border border-slate-800 rounded-2xl p-8 text-center text-slate-500 text-sm">
                لا توجد تقييمات مسجلة حتى الآن.
            </div>
        @endforelse
    </div>

    <div>{{ $reviews->links() }}</div>
</div>
@endsection
