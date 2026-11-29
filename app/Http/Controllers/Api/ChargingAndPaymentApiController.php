<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChargingSession;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\ChargingAutomationService;
use App\Services\FCMService;
use App\Traits\ApiPortalHelpers;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ChargingAndPaymentApiController extends Controller
{
    use ApiPortalHelpers;

    // =========================================================================
    // 1. جلسات الشحن للمستخدم (Active Session, History, Simulate, User Stop)
    // =========================================================================

    public function activeSession(Request $request)
    {
        $this->syncRealTimeSessions();

        $user = $request->user();
        $paidSessionIds = Payment::where('user_id', $user->id)->where('status', 'Paid')->pluck('session_id')->toArray();

        $activeSession = ChargingSession::with(['reservation.station', 'reservation.charger', 'reservation.vehicle'])
            ->whereHas('reservation', fn ($q) => $q->where('user_id', $user->id))
            ->where(function ($q) use ($paidSessionIds) {
                $q->where('charging_status', 'InProgress')->orWhereNotIn('id', $paidSessionIds);
            })
            ->latest()
            ->first();

        if ($activeSession && $activeSession->charging_status === 'InProgress') {
            $elapsedSec = max(0, Carbon::parse($activeSession->actual_start_time)->diffInSeconds(Carbon::now(), false));
            $activeSession->elapsed_seconds = $elapsedSec;
            $activeSession->elapsed_minutes = round($elapsedSec / 60, 2);
        }

        return $this->successResponse('تم جلب الجلسة النشطة محدثة حسب الزمن الفعلي بنجاح.', $activeSession);
    }

    public function chargingHistory(Request $request)
    {
        $this->syncRealTimeSessions();

        $query = ChargingSession::with(['reservation.station', 'reservation.charger', 'reservation.vehicle', 'payment'])
            ->whereHas('reservation', fn ($q) => $q->where('user_id', $request->user()->id))
            ->orderBy('id', 'desc');

        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }

        return $this->successResponse('تم جلب سجل الشحن بنجاح.', $query->get());
    }

    public function simulateSession($sessionId)
    {
        $this->syncRealTimeSessions();

        $session = ChargingSession::with(['reservation.vehicle', 'reservation.charger'])->findOrFail($sessionId);

        if ($session->charging_status !== 'InProgress') {
            return $this->errorResponse('الجلسة ليست قيد الشحن حالياً.', 400);
        }

        $elapsedSec = max(0, Carbon::parse($session->actual_start_time)->diffInSeconds(Carbon::now(), false));
        $session->elapsed_seconds = $elapsedSec;
        $session->elapsed_minutes = round($elapsedSec / 60, 2);

        return $this->successResponse('تم تحديث القراءة رياضياً حسب الزمن الفعلي المنقضي.', $session);
    }

    public function userStopSession(Request $request, $sessionId)
    {
        $this->syncRealTimeSessions();

        $session = ChargingSession::with(['reservation.charger', 'reservation'])->findOrFail($sessionId);

        if ($session->reservation->user_id !== $request->user()->id) {
            return $this->errorResponse('غير مصرح لك بإيقاف هذه الجلسة.', 403);
        }
        if ($session->charging_status !== 'InProgress') {
            return $this->errorResponse('الجلسة منتهية بالفعل.', 400);
        }

        $now = Carbon::now();
        $charger = $session->reservation->charger;
        $pricing = $this->getPricingSettings();

        $pricePerKwhSyp = $session->price_per_kwh !== null
            ? (float) $session->price_per_kwh
            : (float) ($charger->type === 'AC' ? $pricing->ac_price_syp : $pricing->dc_price_syp);

        $energyCostSyp = round($session->energy_delivered_kwh * $pricePerKwhSyp, 0);
        $graceEnd = $now->copy()->addMinutes(10);

        $session->update([
            'charging_status'       => 'Completed',
            'actual_end_time'       => $now,
            'session_end_reason'    => 'UserStop',
            'grace_period_end_time' => $graceEnd,
            'final_cost'            => $energyCostSyp,
        ]);

        $session->reservation->update(['status' => 'Completed']);
        $charger->update(['status' => 'Charging Completed']);

        FCMService::sendAndSave(
            $request->user()->id,
            '🛑 تم إيقاف الشحن بناءً على طلبك (User Stop)',
            "تم إيقاف شحن مركبتك عند نسبة ({$session->current_soc}%) وتكلفة طاقة (" . number_format($energyCostSyp) . " ل.س). بدأت مهلة السماح المجانية (10 دقائق).",
            'ChargingCompleted',
            true
        );

        return $this->successResponse('تم إيقاف الشحن بناءً على طلبك (User Stop) وبدأت مهلة السماح (10 دقائق).', $session);
    }

    // =========================================================================
    // 2. عمليات الشحن الإدارية (Start, Stop, Departure, Needing Stop)
    // =========================================================================

    public function sessionsNeedingStop(Request $request)
    {
        $this->syncRealTimeSessions();

        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'sessions.view')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $managerStationId = $this->getManagerStationId($user);
        $query = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.charger'])
            ->where('charging_status', 'InProgress')
            ->whereColumn('current_soc', '>=', 'target_soc');

        if ($managerStationId !== null) {
            $query->whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId));
        }

        return $this->successResponse('تم جلب الجلسات التي وصلت للهدف وتحتاج إيقافاً.', $query->get());
    }

    public function startCharging(Request $request, $reservationId)
    {
        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'sessions.create')) {
            return $this->errorResponse('غير مصرح لك بتنفيذ هذا الإجراء.', 403);
        }

        $reservation = Reservation::with(['vehicle', 'charger', 'user'])->findOrFail($reservationId);

        if (!$this->canManageStation($user, $reservation->station_id)) {
            return $this->errorResponse('عذراً، لا يمكنك بدء الشحن لحجز في محطة أخرى غير محطتك المخصصة.', 403);
        }

        if ($reservation->status !== 'Confirmed') {
            return $this->errorResponse('الحجز ليس مؤكداً.', 400);
        }

        $charger = $reservation->charger;
        if (in_array($charger->status, ['OutOfService', 'Out of Service', 'Maintenance', 'Busy', 'Charging Completed'])) {
            return $this->errorResponse('لا يمكن بدء جلسة على شاحن مشغول أو خارج الخدمة.', 400);
        }

        $vehicle = $reservation->vehicle;
        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);

        if ($actualPower <= 0) {
            return $this->errorResponse('القدرة الفعلية للشحن يجب أن تكون أكبر من صفر.', 400);
        }

        $unitPriceSyp = app(ChargingAutomationService::class)->getUnitPriceForCharger($charger);

        $session = ChargingSession::create([
            'reservation_id'       => $reservation->id,
            'actual_start_time'    => Carbon::now(),
            'current_soc'          => $reservation->current_soc_at_booking,
            'target_soc'           => $reservation->target_soc,
            'energy_delivered_kwh' => 0,
            'actual_power_kw'      => $actualPower,
            'price_per_kwh'        => $unitPriceSyp,
            'charging_status'      => 'InProgress',
        ]);

        $charger->update(['status' => 'Busy']);

        Reservation::where('user_id', $reservation->user_id)
            ->whereIn('status', ['NoShow', 'Cancelled'])
            ->update(['status' => 'Cancelled', 'cancellation_reason' => 'ClearedBySession']);

        if ($reservation->user) {
            $reservation->user->update(['no_show_count' => 0]);
        }

        FCMService::sendAndSave(
            $reservation->user_id,
            '⚡ بدأت جلسة شحن مركبتك',
            "بدأ شحن سيارتك ({$vehicle->manufacturer} {$vehicle->model}) على الشاحن ({$charger->code}) بقدرة {$actualPower} kW.",
            'ChargingStarted',
            true
        );

        return $this->successResponse('تم تأكيد وصول المركبة وبدء جلسة الشحن بنجاح.', $session, 201);
    }

    public function stopCharging(Request $request, $sessionId)
    {
        $this->syncRealTimeSessions();

        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'sessions.update')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $session = ChargingSession::with(['reservation.charger', 'reservation'])->findOrFail($sessionId);

        if (!$this->canManageStation($user, $session->reservation->station_id ?? null)) {
            return $this->errorResponse('عذراً، لا يمكنك إيقاف جلسة في محطة أخرى.', 403);
        }

        if ($session->charging_status !== 'InProgress') {
            return $this->errorResponse('الجلسة منتهية بالفعل.', 400);
        }

        $now = Carbon::now();
        $charger = $session->reservation->charger;
        $pricing = $this->getPricingSettings();

        $pricePerKwhSyp = $session->price_per_kwh !== null
            ? (float) $session->price_per_kwh
            : (float) ($charger->type === 'AC' ? $pricing->ac_price_syp : $pricing->dc_price_syp);

        $energyCostSyp = round($session->energy_delivered_kwh * $pricePerKwhSyp, 0);
        $graceEnd = $now->copy()->addMinutes(10);

        $session->update([
            'charging_status'       => 'Completed',
            'actual_end_time'       => $now,
            'session_end_reason'    => $request->input('reason', 'TargetReached'),
            'grace_period_end_time' => $graceEnd,
            'final_cost'            => $energyCostSyp,
        ]);

        $session->reservation->update(['status' => 'Completed']);
        $charger->update(['status' => 'Charging Completed']);

        FCMService::sendAndSave(
            $session->reservation->user_id,
            '✅ اكتمل شحن مركبتك (مهلة السماح 10 دقائق)',
            "انتهى شحن مركبتك على الشاحن ({$charger->code}). تكلفة الطاقة: " . number_format($energyCostSyp) . " ل.س. يرجى إخلاء الموقف قبل الساعة {$graceEnd->format('H:i')} لتجنب غرامة التأخير.",
            'ChargingCompleted',
            true
        );

        return $this->successResponse('تم إيقاف الشحن وبدأت مهلة السماح (10 دقائق).', $session);
    }

    public function confirmDeparture(Request $request, $sessionId)
    {
        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'sessions.update')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $session = ChargingSession::with('reservation.charger')->findOrFail($sessionId);

        if (!$this->canManageStation($user, $session->reservation->station_id ?? null)) {
            return $this->errorResponse('عذراً، لا يمكنك تأكيد مغادرة مركبة في محطة أخرى.', 403);
        }

        if ($session->charging_status !== 'Completed') {
            return $this->errorResponse('يجب إيقاف الشحن أولاً قبل تأكيد المغادرة.', 400);
        }

        if ($session->vacated_at !== null) {
            return $this->errorResponse('تم تأكيد مغادرة السيارة مسبقاً.', 400);
        }

        $now = Carbon::now();
        $gracePeriodEnd = Carbon::parse($session->grace_period_end_time);
        $pricing = $this->getPricingSettings();
        $overstayFee = 0;

        if ($now->greaterThan($gracePeriodEnd)) {
            $overstayMinutes = $gracePeriodEnd->diffInMinutes($now);
            $overstayFee = ceil($overstayMinutes / 5) * $pricing->overstay_fee_syp;
        }

        $energyCost = round($session->final_cost, 0);
        $finalCost = round($energyCost + $overstayFee, 0);

        $session->update([
            'vacated_at'           => $now,
            'overstay_fee_accrued' => $overstayFee,
            'final_cost'           => $finalCost,
        ]);

        $payment = Payment::updateOrCreate(
            ['session_id' => $session->id],
            [
                'user_id'      => $session->reservation->user_id,
                'energy_cost'  => $energyCost,
                'overstay_fee' => $overstayFee,
                'total_amount' => $finalCost,
                'status'       => 'Pending',
            ]
        );

        FCMService::sendAndSave(
            $session->reservation->user_id,
            '🧾 فاتورة جلسة الشحن جاهزة للسداد',
            "تم تأكيد مغادرة المركبة. إجمالي الفاتورة النهائي: " . number_format($finalCost) . " ل.س.",
            'ChargingCompleted',
            true
        );

        return $this->successResponse('تم تأكيد المغادرة وإصدار الفاتورة النهائية.', [
            'session' => $session,
            'payment' => $payment,
        ]);
    }

    // =========================================================================
    // 3. المدفوعات، المحفظة الإلكترونية، تعبئة الإدارة، والتسعير
    // =========================================================================

    public function processPayment(Request $request)
    {
        $request->validate([
            'session_id'     => 'required|exists:charging_sessions,id',
            'payment_method' => 'required|in:Wallet,Cash,Stripe',
        ]);

        $session = ChargingSession::with(['reservation.charger', 'reservation.station'])->findOrFail($request->session_id);

        if ($session->charging_status !== 'Completed' || is_null($session->vacated_at)) {
            return $this->errorResponse('لا يمكن الدفع قبل إيقاف الشحن وتأكيد مغادرة المركبة من قبل مدير المحطة.', 400);
        }

        $netEnergyCost = max(0, $session->final_cost - $session->overstay_fee_accrued);

        $payment = Payment::firstOrCreate(
            ['session_id' => $session->id],
            [
                'user_id'      => $session->reservation->user_id,
                'energy_cost'  => round($netEnergyCost, 0),
                'overstay_fee' => round($session->overstay_fee_accrued, 0),
                'total_amount' => round($session->final_cost, 0),
                'status'       => 'Pending',
            ]
        );

        if ($payment->status === 'Paid') {
            return $this->errorResponse('تم سداد هذه الجلسة مسبقاً.', 400);
        }

        $payerId = $session->reservation->user_id;

        DB::beginTransaction();
        try {
            if ($request->payment_method === 'Wallet') {
                $wallet = Wallet::firstOrCreate(['user_id' => $payerId], ['balance' => 0]);

                if ($wallet->balance < $payment->total_amount) {
                    DB::rollBack();
                    FCMService::sendAndSave(
                        $payerId,
                        '❌ تعذر إتمام الدفع عبر المحفظة',
                        'رصيد المحفظة غير كافٍ لإتمام الدفع. يرجى شحن المحفظة أو اختيار طريقة دفع أخرى.',
                        'PaymentFailed',
                        false
                    );
                    return $this->errorResponse('رصيد المحفظة غير كافٍ (' . number_format($wallet->balance) . ' ل.س). اختر طريقة دفع أخرى.', 400);
                }

                $wallet->balance -= $payment->total_amount;
                $wallet->save();

                WalletTransaction::create([
                    'wallet_id'     => $wallet->id,
                    'type'          => 'Charging Payment',
                    'amount'        => $payment->total_amount,
                    'balance_after' => $wallet->balance,
                    'reference'     => 'سداد فاتورة جلسة شحن #' . $session->id,
                ]);
            }

            $payment->update([
                'payment_method' => $request->payment_method,
                'status'         => 'Paid',
                'paid_at'        => now(),
            ]);

            if ($session->reservation && $session->reservation->charger_id) {
                $this->releaseChargerIfNoOtherBookings((int) $session->reservation->charger_id);
            }

            DB::commit();

            FCMService::sendAndSave(
                $payerId,
                '✅ تم الدفع بنجاح وتحرير الشاحن',
                "تم سداد مبلغ " . number_format($payment->total_amount) . " ل.س للجلسة رقم #{$session->id} بنجاح.",
                'PaymentSuccessful',
                true
            );

            return $this->successResponse('تم سداد الفاتورة وتحرير الشاحن بنجاح.', $payment);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->errorResponse('خطأ أثناء معالجة الدفع: ' . $e->getMessage(), 500);
        }
    }

    public function myPayments(Request $request)
    {
        $payments = Payment::with('session.reservation.station')->where('user_id', $request->user()->id)->latest()->get();
        return $this->successResponse('تم جلب سجل المدفوعات بنجاح.', $payments);
    }

    public function walletInfo(Request $request)
    {
        $wallet = Wallet::firstOrCreate(['user_id' => $request->user()->id], ['balance' => 0]);
        $transactions = WalletTransaction::where('wallet_id', $wallet->id)->latest()->get();

        return $this->successResponse('تم جلب بيانات المحفظة بنجاح.', [
            'wallet'       => $wallet,
            'transactions' => $transactions,
        ]);
    }

    public function depositWallet(Request $request)
    {
        $request->validate(['amount' => 'required|numeric|min:1000']);
        $wallet = Wallet::firstOrCreate(['user_id' => $request->user()->id], ['balance' => 0]);
        $wallet->balance += $request->amount;
        $wallet->save();

        $tx = WalletTransaction::create([
            'wallet_id'     => $wallet->id,
            'type'          => 'Deposit',
            'amount'        => $request->amount,
            'balance_after' => $wallet->balance,
            'reference'     => 'شحن رصيد عبر التطبيق',
        ]);

        return $this->successResponse('تم شحن المحفظة بنجاح.', ['wallet' => $wallet, 'transaction' => $tx]);
    }

    public function adminTopupWallet(Request $request, $userId)
    {
        $adminUser = $request->user();
        if (!$this->isManagerOrAdmin($adminUser) && !$this->hasAdminPermission($adminUser, 'payments.create')) {
            return $this->errorResponse('غير مصرح لك بهذا الإجراء.', 403);
        }

        $request->validate(['amount' => 'required|numeric|min:1000']);
        $amountToTopup = (float) $request->amount;

        if (!$this->isSuperAdmin($adminUser) && (int) $adminUser->getRawOriginal('is_admin') === 1) {
            if ((int) $userId === (int) $adminUser->id) {
                return $this->errorResponse('لا يمكن لمدير المحطة شحن عهدته لنفسه.', 403);
            }
            $managerWallet = Wallet::firstOrCreate(['user_id' => $adminUser->id], ['balance' => 0]);
            if ($managerWallet->balance < $amountToTopup) {
                return $this->errorResponse('رصيد العهدة النقدية المتاح لديك (' . number_format($managerWallet->balance) . ' ل.س) لا يكفي لشحن هذا المبلغ.', 400);
            }
            $managerWallet->balance -= $amountToTopup;
            $managerWallet->save();

            WalletTransaction::create([
                'wallet_id'     => $managerWallet->id,
                'type'          => 'ManagerAllocationDeduct',
                'amount'        => $amountToTopup,
                'balance_after' => $managerWallet->balance,
                'reference'     => 'خصم عهدة مقابل شحن حساب مستخدم رقم #' . $userId,
            ]);
        }

        $targetUser = User::findOrFail($userId);
        $wallet = Wallet::firstOrCreate(['user_id' => $targetUser->id], ['balance' => 0]);
        $wallet->balance += $amountToTopup;
        $wallet->save();

        WalletTransaction::create([
            'wallet_id'     => $wallet->id,
            'type'          => 'Deposit',
            'amount'        => $amountToTopup,
            'balance_after' => $wallet->balance,
            'reference'     => 'تعبئة نقدية بواسطة: ' . $adminUser->full_name,
        ]);

        FCMService::sendAndSave(
            $targetUser->id,
            '💵 تم شحن محفظتك النقدية',
            'تم إيداع مبلغ ' . number_format($amountToTopup) . ' ل.س في محفظتك بنجاح.',
            'General',
            true
        );

        return $this->successResponse('تم شحن محفظة المستخدم بنجاح.', $wallet);
    }

    public function updatePricing(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'pricing.update')) {
            return $this->errorResponse('تعديل التسعيرة العامة مخصص للمشرف العام فقط.', 403);
        }

        $request->validate([
            'ac_price_syp'     => 'required|numeric|min:100',
            'dc_price_syp'     => 'required|numeric|min:100',
            'overstay_fee_syp' => 'required|numeric|min:0',
        ]);

        $first = DB::table('pricing')->first();
        if ($first) {
            DB::table('pricing')->where('id', $first->id)->update([
                'ac_price_syp'     => $request->ac_price_syp,
                'dc_price_syp'     => $request->dc_price_syp,
                'overstay_fee_syp' => $request->overstay_fee_syp,
                'updated_at'       => now(),
            ]);
        } else {
            DB::table('pricing')->insert([
                'ac_price_syp'     => $request->ac_price_syp,
                'dc_price_syp'     => $request->dc_price_syp,
                'overstay_fee_syp' => $request->overstay_fee_syp,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
        }

        return $this->successResponse('تم تحديث تسعيرة الكيلوواط الساعي وغرامة التأخير بنجاح.', $this->getPricingSettings());
    }
}
