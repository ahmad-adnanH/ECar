@extends('layouts.panel')
@section('title', 'الإشعارات - ECar')
@section('header', '🔔 إرسال وعرض إشعارات النظام (فردي وجماعي)')

@section('content')
    <div class="grid lg:grid-cols-3 gap-6">
        <div class="space-y-5">
            <!-- إرسال لمستخدم محدد (ADM-035) -->
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
                <h3 class="font-bold text-sm text-emerald-400 mb-4">📩 إرسال إشعار لمستخدم محدد</h3>
                <form method="POST" action="{{ route('notifications.send') }}" class="space-y-3 text-xs">
                    @csrf
                    <div>
                        <label class="block text-slate-400 mb-1">المستخدم</label>
                        <select name="user_id" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                            @foreach($users as $u)
                                <option value="{{ $u->id }}">{{ $u->full_name }} ({{ $u->email }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-slate-400 mb-1">العنوان</label>
                        <input type="text" name="title" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                    </div>
                    <div>
                        <label class="block text-slate-400 mb-1">نص الإشعار</label>
                        <textarea name="body" rows="3" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white"></textarea>
                    </div>
                    <button type="submit" class="w-full bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-black py-2.5 rounded-xl">إرسال الإشعار</button>
                </form>
            </div>

            <!-- بث جماعي لجميع المستخدمين أو لمحطة محددة (ADM-036 / ADM-037) -->
            <div class="bg-slate-900 border border-rose-500/30 rounded-2xl p-5">
                <h3 class="font-bold text-sm text-rose-400 mb-4">🚨 بث إشعار جماعي / طارئ للجميع</h3>
                <form method="POST" action="{{ route('notifications.emergency') }}" class="space-y-3 text-xs">
                    @csrf
                    <div>
                        <label class="block text-slate-400 mb-1">الفئة المستهدفة</label>
                        <select name="station_id" class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                            <option value="">🌐 جميع مستخدمي المنصة</option>
                            @foreach($stations ?? [] as $st)
                                <option value="{{ $st->id }}">📍 عملاء محطة: {{ $st->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-slate-400 mb-1">عنوان الإعلان / التنبيه</label>
                        <input type="text" name="title" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                    </div>
                    <div>
                        <label class="block text-slate-400 mb-1">المحتوى</label>
                        <textarea name="body" rows="3" required class="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white"></textarea>
                    </div>
                    <button type="submit" class="w-full bg-rose-600 hover:bg-rose-500 text-white font-black py-2.5 rounded-xl">بث الإشعار الآن 📢</button>
                </form>
            </div>
        </div>

        <div class="lg:col-span-2 bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-3">
            <h3 class="font-bold text-sm text-white mb-2">سجل الإشعارات المرسلة</h3>
            @foreach($notifications as $n)
                <div class="bg-slate-950 border border-slate-800 p-3.5 rounded-xl text-xs space-y-1">
                    <div class="flex justify-between font-bold text-white">
                        <span>{{ $n->title }} (إلى: {{ $n->user->full_name ?? '' }})</span>
                        <span class="text-slate-500">{{ $n->created_at }}</span>
                    </div>
                    <p class="text-slate-400">{!! $n->body !!}</p>
                </div>
            @endforeach
        </div>
    </div>
@endsection
