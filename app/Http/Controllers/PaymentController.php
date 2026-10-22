<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\ChargingSession;
use App\Models\Payment;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    /**
     * معالجة عملية الدفع لجلسة الشحن
     */
    public function process(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:charging_sessions,id',
            'payment_method' => 'required|in:Wallet,Cash,Stripe' //[cite: 37]
        ]);

        $session = ChargingSession::with('reservation')->findOrFail($request->session_id);

        // التأكد من أن الجلسة مكتملة وتم تأكيد المغادرة[cite: 14, 15]
        if ($session->charging_status !== 'Completed') {
            return response()->json(['error' => 'لا يمكن الدفع قبل اكتمال جلسة الشحن'], 400);
        }
        if (is_null($session->vacated_at)) {
            return response()->json(['error' => 'يجب تأكيد مغادرة السيارة أولاً لحساب الرسوم النهائية'], 400);
        }

        // جلب أو إنشاء سجل الدفع الأساسي[cite: 10, 11]
        $payment = Payment::firstOrCreate(
            ['session_id' => $session->id],
            [
                'user_id' => $session->reservation->user_id,
                'energy_cost' => $session->final_cost - $session->overstay_fee_accrued,
                'overstay_fee' => $session->overstay_fee_accrued,
                'total_amount' => $session->final_cost,
                'status' => 'Pending' //[cite: 11]
            ]
        );

        if ($payment->status === 'Paid') {
            return response()->json(['error' => 'تم دفع هذه الجلسة مسبقاً'], 400);
        }

        DB::beginTransaction();
        try {
            if ($request->payment_method === 'Wallet') {
                $wallet = Wallet::firstOrCreate(
                    ['user_id' => $session->reservation->user_id],
                    ['balance' => 0]
                );

                // التحقق من الرصيد الكافي (قاعدة BR-011)[cite: 37]
                if ($wallet->balance < $payment->total_amount) {
                    return response()->json(['error' => 'رصيد المحفظة غير كافٍ. يرجى الشحن أو اختيار طريقة دفع أخرى'], 400); //[cite: 14]
                }

                // خصم الرصيد[cite: 37]
                $wallet->balance -= $payment->total_amount;
                $wallet->save();

                // تسجيل حركة المحفظة[cite: 37]
                WalletTransaction::create([
                    'wallet_id' => $wallet->id,
                    'type' => 'Charging Payment',
                    'amount' => $payment->total_amount,
                    'balance_after' => $wallet->balance,
                    'reference' => 'Session ' . $session->id,
                ]);
            }

            // تحديث حالة الدفع إلى مدفوع[cite: 15]
            $payment->update([
                'payment_method' => $request->payment_method,
                'status' => 'Paid',
                'paid_at' => now(),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'تم إتمام عملية الدفع بنجاح وإغلاق الجلسة',
                'data' => $payment
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'حدث خطأ أثناء معالجة الدفع'], 500);
        }
    }

    /**
     * شحن رصيد المحفظة
     */
    public function deposit(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'amount' => 'required|numeric|min:1'
        ]);

        $wallet = Wallet::firstOrCreate(
            ['user_id' => $request->user_id],
            ['balance' => 0]
        );

        $wallet->balance += $request->amount;
        $wallet->save();

        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'type' => 'Deposit',
            'amount' => $request->amount,
            'balance_after' => $wallet->balance,
            'reference' => 'Deposit via API',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'تم شحن المحفظة بنجاح',
            'balance' => $wallet->balance
        ]);
    }
}
