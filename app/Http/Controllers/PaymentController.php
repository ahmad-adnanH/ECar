<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\ChargingSession;
use App\Models\Payment;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use App\Services\FCMService;

class PaymentController extends Controller
{
    /**
     * معالجة عملية الدفع لجلسة الشحن (Post-Paid)
     */
    public function process(Request $request)
    {
        $request->validate([
            'session_id'     => 'required|exists:charging_sessions,id',
            'payment_method' => 'required|in:Wallet,Cash,Stripe'
        ]);

        $session = ChargingSession::with('reservation.charger')->findOrFail($request->session_id);

        if ($session->charging_status !== 'Completed') {
            return response()->json(['success' => false, 'message' => 'لا يمكن الدفع قبل اكتمال جلسة الشحن'], 400);
        }
        if (is_null($session->vacated_at)) {
            return response()->json(['success' => false, 'message' => 'يجب تأكيد مغادرة السيارة أولاً لحساب الرسوم النهائية'], 400);
        }

        $payment = Payment::firstOrCreate(
            ['session_id' => $session->id],
            [
                'user_id'      => $session->reservation->user_id,
                'energy_cost'  => round($session->final_cost - $session->overstay_fee_accrued, 2),
                'overstay_fee' => $session->overstay_fee_accrued,
                'total_amount' => $session->final_cost,
                'status'       => 'Pending'
            ]
        );

        if ($payment->status === 'Paid') {
            return response()->json(['success' => false, 'message' => 'تم دفع هذه الجلسة مسبقاً'], 400);
        }

        DB::beginTransaction();
        try {
            if ($request->payment_method === 'Wallet') {
                $wallet = Wallet::firstOrCreate(
                    ['user_id' => $session->reservation->user_id],
                    ['balance' => 0]
                );

                if ($wallet->balance < $payment->total_amount) {
                    DB::rollBack();

                    // إرسال إشعار فشل الدفع وبقاء الدفع Pending ليختار المستخدم طريقة أخرى
                    FCMService::sendAndSave(
                        $payment->user_id,
                        'فشلت عملية الدفع',
                        'رصيد المحفظة غير كافٍ لإتمام الدفع. يرجى شحن المحفظة أو اختيار طريقة دفع أخرى.',
                        'PaymentFailed'
                    );

                    return response()->json([
                        'success' => false,
                        'message' => 'تعذر إتمام الدفع لعدم كفاية رصيد المحفظة، اختر طريقة دفع أخرى.'
                    ], 400);
                }

                $wallet->balance -= $payment->total_amount;
                $wallet->save();

                WalletTransaction::create([
                    'wallet_id'     => $wallet->id,
                    'type'          => 'Charging Payment',
                    'amount'        => $payment->total_amount,
                    'balance_after' => $wallet->balance,
                    'reference'     => 'Session #' . $session->id,
                ]);
            }

            $payment->update([
                'payment_method' => $request->payment_method,
                'status'         => 'Paid',
                'paid_at'        => now(),
            ]);

            // تحرير الشاحن ليصبح Available بعد نجاح الدفع وإغلاق العملية
            if ($session->reservation && $session->reservation->charger) {
                $session->reservation->charger->update(['status' => 'Available']);
            }

            DB::commit();

            FCMService::sendAndSave(
                $payment->user_id,
                'تم الدفع بنجاح',
                'تم سداد رسوم جلسة الشحن بنجاح وإغلاق الجلسة.',
                'PaymentSuccessful'
            );

            return response()->json([
                'success' => true,
                'message' => 'تم إتمام عملية الدفع بنجاح وتحرير الشاحن',
                'data'    => $payment
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'حدث خطأ أثناء معالجة الدفع'], 500);
        }
    }

    /**
     * شحن رصيد المحفظة
     */
    public function deposit(Request $request)
    {
        $request->validate([
            'user_id' => 'nullable|exists:users,id',
            'amount'  => 'required|numeric|min:1'
        ]);

        $userId = $request->user_id ?? auth()->id();

        $wallet = Wallet::firstOrCreate(
            ['user_id' => $userId],
            ['balance' => 0]
        );

        $wallet->balance += $request->amount;
        $wallet->save();

        WalletTransaction::create([
            'wallet_id'     => $wallet->id,
            'type'          => 'Deposit',
            'amount'        => $request->amount,
            'balance_after' => $wallet->balance,
            'reference'     => 'Deposit via API',
        ]);

        FCMService::sendAndSave(
            $userId,
            'إيداع ناجح',
            'تم إيداع مبلغ ' . $request->amount . ' في محفظتك بنجاح.',
            'WalletDeposit'
        );

        return response()->json([
            'success' => true,
            'message' => 'تم شحن المحفظة بنجاح',
            'data'    => ['balance' => $wallet->balance]
        ]);
    }

    /**
     * عرض رصيد المحفظة وسجل حركاتها للمستخدم الحالي
     */
    public function walletInfo()
    {
        $wallet = Wallet::with(['transactions' => function ($q) {
            $q->orderBy('created_at', 'desc');
        }])->firstOrCreate(
            ['user_id' => auth()->id()],
            ['balance' => 0]
        );

        return response()->json([
            'success' => true,
            'data'    => $wallet
        ]);
    }

    /**
     * عرض سجل المدفوعات للمستخدم الحالي
     */
    public function myPayments()
    {
        $payments = Payment::with('session.reservation.station')
            ->where('user_id', auth()->id())
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $payments
        ]);
    }
}
