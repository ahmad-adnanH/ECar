@extends('layouts.panel')
@section('title', 'إدارة المدفوعات والمحافظ - ECar')
@section('header', '💳 إدارة المدفوعات والاسترداد وسجل حركات المحفظة')

@section('content')
@php
    $isSuperAdmin = auth()->user() && (((int) auth()->user()->getRawOriginal('is_admin') === 2) || in_array(auth()->user()->email, ['admin@ecar.com', 'ecarsy2030@gmail.com']));
@endphp

<div class="space-y-6">
    <!-- ملخص سريع -->
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 text-xs">
        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
            <span class="text-slate-400">المدفوعات المحصلة (Paid)</span>
            <div class="text-xl font-black text-emerald-400 mt-1">{{ number_format($totals['paid']) }} ل.س</div>
        </div>
        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
            <span class="text-slate-400">المعلقة (Pending)</span>
            <div class="text-xl font-black text-amber-400 mt-1">{{ number_format($totals['pending']) }} ل.س</div>
        </div>
        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
            <span class="text-slate-400">العمليات الفاشلة (Failed)</span>
            <div class="text-xl font-black text-rose-400 mt-1">{{ $totals['failed'] }}</div>
        </div>
        <div class="bg-slate-900 border border-slate-800 p-4 rounded-2xl">
            <span class="text-slate-400">المبالغ المستردة (Refunded)</span>
            <div class="text-xl font-black text-cyan-400 mt-1">{{ number_format($totals['refunded']) }} ل.س</div>
        </div>
    </div>

    <!-- فلترة المدفوعات -->
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-4">
        <form method="GET" action="{{ route('payments.page') }}" class="flex flex-wrap gap-3 text-xs items-end">
            <div>
                <label class="block text-slate-400 mb-1">حالة الدفع</label>
                <select name="status" class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                    <option value="">الكل</option>
                    <option value="Paid" {{ request('status') === 'Paid' ? 'selected' : '' }}>Paid</option>
                    <option value="Pending" {{ request('status') === 'Pending' ? 'selected' : '' }}>Pending</option>
                    <option value="Failed" {{ request('status') === 'Failed' ? 'selected' : '' }}>Failed</option>
                    <option value="Refunded" {{ request('status') === 'Refunded' ? 'selected' : '' }}>Refunded</option>
                </select>
            </div>
            <div>
                <label class="block text-slate-400 mb-1">طريقة الدفع</label>
                <select name="payment_method" class="bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-white">
                    <option value="">الكل</option>
                    <option value="Wallet" {{ request('payment_method') === 'Wallet' ? 'selected' : '' }}>Wallet</option>
                    <option value="Cash" {{ request('payment_method') === 'Cash' ? 'selected' : '' }}>Cash</option>
                    <option value="Stripe" {{ request('payment_method') === 'Stripe' ? 'selected' : '' }}>Stripe</option>
                </select>
            </div>
            <button type="submit" class="bg-emerald-500 text-slate-950 font-black px-5 py-2 rounded-xl">تصفية</button>
        </form>
    </div>

    <!-- جدول المدفوعات -->
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 overflow-x-auto space-y-4">
        <h3 class="font-bold text-sm text-white">سجل الفواتير والمدفوعات</h3>
        <table class="w-full text-right text-xs">
            <thead class="bg-slate-950 text-slate-400 border-b border-slate-800">
                <tr>
                    <th class="p-3">#</th>
                    <th class="p-3">المستخدم</th>
                    <th class="p-3">المحطة / الجلسة</th>
                    <th class="p-3">الطاقة + التأخير</th>
                    <th class="p-3">الإجمالي</th>
                    <th class="p-3">الطريقة</th>
                    <th class="p-3">الحالة</th>
                    <th class="p-3">إجراء</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-800">
                @forelse($payments as $pay)
                    <tr>
                        <td class="p-3 font-bold">#{{ $pay->id }}</td>
                        <td class="p-3 font-bold text-white">{{ $pay->user->full_name ?? '-' }}</td>
                        <td class="p-3">{{ $pay->session->reservation->station->name ?? '-' }} (جلسة #{{ $pay->session_id }})</td>
                        <td class="p-3">{{ number_format($pay->energy_cost) }} + <span class="text-rose-400">{{ number_format($pay->overstay_fee) }}</span></td>
                        <td class="p-3 font-black text-emerald-400">{{ number_format($pay->total_amount) }} ل.س</td>
                        <td class="p-3">{{ $pay->payment_method ?? '-' }}</td>
                        <td class="p-3">
                            <span class="px-2.5 py-0.5 rounded-full font-bold bg-slate-800 text-slate-200">{{ $pay->status }}</span>
                        </td>
                        <td class="p-3">
                            @if($isSuperAdmin && $pay->status === 'Paid')
                                <form method="POST" action="{{ route('payments.refund', $pay->id) }}" onsubmit="return confirm('تأكيد استرداد المبلغ للمستخدم؟');">
                                    @csrf
                                    <button type="submit" class="bg-amber-500/20 hover:bg-amber-500 text-amber-300 hover:text-slate-950 px-3 py-1 rounded-lg font-bold">استرداد Refund</button>
                                </form>
                            @else
                                <span class="text-slate-500">—</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="p-6 text-center text-slate-500">لا توجد مدفوعات مطابقة.</td></tr>
                @endforelse
            </tbody>
        </table>
        <div class="pt-2">{{ $payments->links() }}</div>
    </div>

    <!-- أحدث حركات المحفظة (ADM-028) -->
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 overflow-x-auto space-y-3">
        <h3 class="font-bold text-sm text-cyan-400">أحدث حركات المحفظة (Wallet Transactions)</h3>
        <table class="w-full text-right text-xs">
            <thead class="bg-slate-950 text-slate-400 border-b border-slate-800">
                <tr>
                    <th class="p-2.5">المستخدم</th>
                    <th class="p-2.5">نوع الحركة</th>
                    <th class="p-2.5">المبلغ</th>
                    <th class="p-2.5">الرصيد بعد الحركة</th>
                    <th class="p-2.5">المرجع</th>
                    <th class="p-2.5">التاريخ</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-800">
                @foreach($walletTransactions as $tx)
                    <tr>
                        <td class="p-2.5 font-bold text-white">{{ $tx->wallet->user->full_name ?? '-' }}</td>
                        <td class="p-2.5">{{ $tx->type }}</td>
                        <td class="p-2.5 font-black text-emerald-400">{{ number_format($tx->amount) }} ل.س</td>
                        <td class="p-2.5">{{ number_format($tx->balance_after) }} ل.س</td>
                        <td class="p-2.5 text-slate-400">{{ $tx->reference }}</td>
                        <td class="p-2.5 text-slate-500">{{ $tx->created_at }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
