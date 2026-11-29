@extends('layouts.panel')
@section('title', 'إدارة الشواحن - ECar')
@section('header', '🔌 إدارة الشواحن والمقابس وحالاتها التشغيلية')

@section('content')
    <div class="grid lg:grid-cols-3 gap-6">
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 h-fit">
            <h3 class="font-bold text-sm text-cyan-400 mb-4">➕ إضافة شاحن ومقبس جديد</h3>
            <form method="POST" action="{{ route('admin.chargers.store') }}" class="space-y-3 text-xs">
                @csrf
                <div>
                    <label class="block text-slate-400 mb-1">المحطة</label>
                    <select name="station_id" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                        @foreach($stations as $st)
                            <option value="{{ $st->id }}">{{ $st->name }} ({{ $st->city }})</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-slate-400 mb-1">كود الشاحن</label>
                    <input type="text" name="code" required placeholder="مثال: DC-100-CCS" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-slate-400 mb-1">النوع (AC/DC)</label>
                        <select name="type" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                            <option value="DC">DC سريع</option>
                            <option value="AC">AC عادي</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-slate-400 mb-1">القدرة (kW)</label>
                        <input type="number" step="0.1" name="max_power_kw" required value="50" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                    </div>
                </div>
                <div>
                    <label class="block text-slate-400 mb-1">نوع المقبس (Connector)</label>
                    <select name="connector_type" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                        <option value="CCS2">CCS2</option>
                        <option value="Type 2">Type 2</option>
                        <option value="CHAdeMO">CHAdeMO</option>
                    </select>
                </div>
                <button type="submit" class="w-full bg-cyan-500 hover:bg-cyan-400 text-slate-950 font-black py-2.5 rounded-xl">إضافة الشاحن</button>
            </form>
        </div>

        <div class="lg:col-span-2 bg-slate-900 border border-slate-800 rounded-2xl p-5">
            <h3 class="font-bold text-sm text-white mb-4">قائمة الشواحن وتغيير حالتها</h3>
            <div class="grid sm:grid-cols-2 gap-3">
                @foreach($chargers as $ch)
                    <div class="bg-slate-950 border border-slate-800 rounded-xl p-4 space-y-3 text-xs">
                        <div class="flex items-center justify-between">
                            <span class="font-bold text-sm text-white">{{ $ch->code }}</span>
                            <span class="px-2 py-0.5 rounded bg-slate-800 text-emerald-400 font-bold">{{ $ch->status }}</span>
                        </div>
                        <div class="text-slate-400">المحطة: {{ $ch->station->name ?? '' }} | {{ $ch->type }} ({{ $ch->max_power_kw }} kW)</div>
                        <form method="POST" action="{{ route('manager.chargers.status', $ch->id) }}" class="flex gap-2">
                            @csrf
                            <select name="status" class="flex-1 bg-slate-900 border border-slate-700 rounded-lg px-2 py-1.5 text-white">
                                <option value="Available" {{ $ch->status === 'Available' ? 'selected' : '' }}>Available</option>
                                <option value="Maintenance" {{ $ch->status === 'Maintenance' ? 'selected' : '' }}>Maintenance</option>
                                <option value="OutOfService" {{ $ch->status === 'OutOfService' ? 'selected' : '' }}>OutOfService</option>
                            </select>
                            <button type="submit" class="bg-slate-800 hover:bg-slate-700 text-white px-3 py-1.5 rounded-lg font-bold">تحديث</button>
                        </form>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
@endsection
