<?php

namespace App\Http\Controllers;

use App\Models\Charger;
use App\Models\ChargingSession;
use App\Models\Connector;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\ChargingAutomationService;
use App\Services\FCMService;
use App\Traits\PortalHelpers;
use Carbon\Carbon;
use Illuminate\Http\Request;

class StationOperationController extends Controller
{
    use PortalHelpers;

    public function startCharging($reservationId)
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بتنفيذ هذا الإجراء.');
        }

        $reservation = Reservation::with(['vehicle', 'charger', 'user'])->findOrFail($reservationId);

        if (!$this->canManageStation($reservation->station_id)) {
            return back()->with('error', 'عذراً، لا يمكنك بدء الشحن لحجز في محطة أخرى غير محطتك المخصصة.');
        }

        if ($reservation->status !== 'Confirmed') {
            return back()->with('error', 'لا يمكن بدء الشحن، الحجز ليس مؤكداً.');
        }

        $charger = $reservation->charger;
        if (in_array($charger->status, ['Busy', 'Maintenance', 'OutOfService', 'Out of Service', 'Charging Completed'])) {
            return back()->with('error', 'لا يمكن بدء جلسة على شاحن مشغول أو خارج الخدمة حالياً.');
        }

        $vehicle = $reservation->vehicle;
        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);

        if ($actualPower <= 0) {
            return back()->with('error', 'القدرة الفعلية للشحن يجب أن تكون أكبر من صفر.');
        }

        $unitPriceSyp = app(ChargingAutomationService::class)->getUnitPriceForCharger($charger);

        ChargingSession::create([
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

        return back()->with('success', 'تم تأكيد وصول العميل وبدء جلسة الشحن وإرسال الإشعار للمستخدم!');
    }

    public function markNoShow(Request $request, $reservationId)
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بتنفيذ هذا الإجراء.');
        }

        $reservation = Reservation::with('user')->findOrFail($reservationId);

        if (!$this->canManageStation($reservation->station_id)) {
            return back()->with('error', 'عذراً، لا تملك صلاحية تعديل حجوزات محطة أخرى.');
        }

        if ($reservation->status !== 'Confirmed') {
            return back()->with('error', 'الحجز ليس في حالة تأكيد.');
        }

        $type = $request->input('type', 'NoShow');

        if ($type === 'LateArrival') {
            $reservation->update([
                'status'              => 'Cancelled',
                'cancelled_by'        => 'Manager',
                'cancellation_reason' => 'LateArrival',
                'cancelled_at'        => Carbon::now(),
            ]);
        } else {
            $reservation->update([
                'status'              => 'NoShow',
                'cancelled_by'        => 'Manager',
                'cancellation_reason' => 'NoShow',
                'cancelled_at'        => Carbon::now(),
            ]);
        }

        if ($reservation->user) {
            $reservation->user->increment('no_show_count');
        }

        $this->releaseChargerIfNoOtherBookings((int) $reservation->charger_id);

        $newCount = $this->getConsecutiveNoShowCount($reservation->user_id);

        FCMService::sendAndSave(
            $reservation->user_id,
            '⚠️ إلغاء الحجز بسبب عدم الحضور بالوقت المحدد',
            "تم تسجيل حالة ({$type}) لحجزك رقم #{$reservation->id}. عداد الغياب المتتالي الحالي: ({$newCount}/3).",
            'ReservationCancelled',
            true
        );

        return back()->with('success', "تم تسجيل ({$type}) وتحرير الشاحن. عداد الغياب المتتالي للمستخدم الآن: ({$newCount}/3).");
    }

    public function stopCharging(Request $request, $sessionId)
    {
        $this->syncRealTimeSessions();

        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بتنفيذ هذا الإجراء.');
        }

        $session = ChargingSession::with(['reservation.charger', 'reservation'])->findOrFail($sessionId);

        if (!$this->canManageStation($session->reservation->station_id ?? null)) {
            return back()->with('error', 'عذراً، لا يمكنك إيقاف جلسة شحن تابعة لمحطة أخرى.');
        }

        if ($session->charging_status !== 'InProgress') {
            return back()->with('error', 'الجلسة منتهية بالفعل.');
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
            "انتهى شحن مركبتك على الشاحن ({$charger->code}). تكلفة الطاقة: " . number_format($energyCostSyp) . " ل.س. يرجى إخلاء الموقف قبل الساعة {$graceEnd->format('H:i')} لتجنب غرامة التأخير (" . number_format($pricing->overstay_fee_syp) . " ل.س لكل 5 دقائق).",
            'ChargingCompleted',
            true
        );

        return back()->with('success', 'تم إيقاف الشحن وبدأت فترة السماح المجانية (10 دقائق). التكلفة: ' . number_format($energyCostSyp) . ' ل.س');
    }

    public function confirmDeparture($sessionId)
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بتنفيذ هذا الإجراء.');
        }

        $session = ChargingSession::with('reservation.charger')->findOrFail($sessionId);

        if (!$this->canManageStation($session->reservation->station_id ?? null)) {
            return back()->with('error', 'عذراً، لا يمكنك تأكيد مغادرة مركبة في محطة أخرى.');
        }

        if ($session->charging_status !== 'Completed') {
            return back()->with('error', 'يجب إيقاف الشحن أولاً قبل تأكيد المغادرة.');
        }

        if (!is_null($session->vacated_at)) {
            return back()->with('error', 'تم تأكيد مغادرة السيارة مسبقاً.');
        }

        $now = Carbon::now();
        $gracePeriodEnd = Carbon::parse($session->grace_period_end_time);
        $pricing = $this->getPricingSettings();
        $overstayFee = 0;
        $overstayMinutes = 0;

        if ($now->greaterThan($gracePeriodEnd)) {
            $overstayMinutes = $gracePeriodEnd->diffInMinutes($now);
            $feePeriods = ceil($overstayMinutes / 5);
            $overstayFee = $feePeriods * $pricing->overstay_fee_syp;
        }

        $energyCost = round($session->final_cost, 0);
        $finalCost = round($energyCost + $overstayFee, 0);

        $session->update([
            'vacated_at'           => $now,
            'overstay_fee_accrued' => $overstayFee,
            'final_cost'           => $finalCost,
        ]);

        Payment::updateOrCreate(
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
            "تم تأكيد مغادرة المركبة. إجمالي الفاتورة النهائي: <b>" . number_format($finalCost) . " ل.س</b> (تكلفة الطاقة: " . number_format($energyCost) . " ل.س | غرامة التأخير: " . number_format($overstayFee) . " ل.س). يمكنك السداد الآن عبر محفظتك الإلكترونية أو نقداً.",
            'ChargingCompleted',
            true
        );

        return back()->with('success', "تم تأكيد مغادرة السيارة وإصدار الفاتورة! دقائق التأخير: {$overstayMinutes} د | غرامة التأخير: " . number_format($overstayFee) . " ل.س | الإجمالي: " . number_format($finalCost) . " ل.س");
    }

    public function updateChargerStatus(Request $request, $chargerId)
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بتنفيذ هذا الإجراء.');
        }

        $request->validate(['status' => 'required|in:Available,OutOfService,Maintenance']);
        $charger = Charger::findOrFail($chargerId);

        if (!$this->canManageStation($charger->station_id)) {
            return back()->with('error', 'عذراً، لا تملك صلاحية تغيير حالة شاحن في محطة أخرى.');
        }

        $charger->update(['status' => $request->status]);

        $cancelledCount = 0;
        if (in_array($request->status, ['Maintenance', 'OutOfService'])) {
            $cancelledCount = app(ChargingAutomationService::class)->cancelReservationsForUnavailableCharger($charger);
        }

        $msg = "تم تحديث حالة الشاحن {$charger->code} إلى {$request->status}.";
        if ($cancelledCount > 0) {
            $msg .= " وتم إلغاء ({$cancelledCount}) حجز مؤكد تلقائياً (ChargerUnavailable) وإشعار أصحابها.";
        }

        return back()->with('success', $msg);
    }

    public function resetUserNoShow($userId)
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بتنفيذ هذا الإجراء.');
        }

        Reservation::where('user_id', $userId)
            ->whereIn('status', ['NoShow', 'Cancelled'])
            ->update([
                'status'              => 'Cancelled',
                'cancellation_reason' => 'ResetByAdmin',
            ]);

        User::where('id', $userId)->update(['no_show_count' => 0]);

        FCMService::sendAndSave(
            (int) $userId,
            '🔓 تمت إعادة تفعيل حسابك للحجز',
            'قام مدير المحطة بتصفير عداد الغياب المتتالي لحسابك، يمكنك الآن إجراء حجوزات جديدة.',
            'AdminAlert',
            true
        );

        return back()->with('success', 'تمت إعادة تفعيل المستخدم وتصفير سجل الغياب المتتالي بنجاح.');
    }

    public function adminTopupWallet(Request $request, $userId)
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return back()->with('error', 'غير مصرح لك بهذا الإجراء.');
        }

        $request->validate([
            'amount' => 'required|numeric|min:1000',
        ]);

        $adminUser = auth()->user();
        $amountToTopup = (float) $request->amount;

        if (!$this->isSuperAdminUser() && (int) $adminUser->getRawOriginal('is_admin') === 1) {
            if ((int) $userId === (int) $adminUser->id) {
                return back()->with('error', 'لا يمكن لمدير المحطة شحن عهدته لنفسه؛ يتم تخصيص العهدة بواسطة المشرف العام (Super Admin) فقط.');
            }

            $managerWallet = Wallet::firstOrCreate(['user_id' => $adminUser->id], ['balance' => 0]);

            if ($managerWallet->balance < $amountToTopup) {
                return back()->with('error', 'عذراً، رصيد العهدة النقدية المتاح في حسابك (' . number_format($managerWallet->balance) . ' ل.س) لا يكفي لشحن هذا المبلغ (' . number_format($amountToTopup) . ' ل.س). يرجى مراجعة المشرف العام لزيادة العهدة.');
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

        $stationLabel = 'الإدارة العامة (Super Admin)';
        if (!$this->isSuperAdminUser() && $adminUser->station_id) {
            $stName = Station::where('id', $adminUser->station_id)->value('name');
            $stationLabel = $stName ? "محطة {$stName}" : "محطة #{$adminUser->station_id}";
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
            'reference'     => "تعبئة نقدية في ({$stationLabel}) بواسطة: {$adminUser->full_name}",
        ]);

        FCMService::sendAndSave(
            $targetUser->id,
            '💵 تم شحن محفظتك النقدية',
            "تم إيداع مبلغ <b>" . number_format($amountToTopup) . " ل.س</b> في محفظتك عبر ({$stationLabel}). رصيدك الحالي: <b>" . number_format($wallet->balance) . " ل.س</b>.",
            'General',
            true
        );

        return back()->with('success', "تم شحن محفظة ({$targetUser->full_name}) بمبلغ " . number_format($amountToTopup) . " ل.س بنجاح.");
    }

    public function storeCharger(Request $request)
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بإضافة شواحن.');
        }

        $request->validate([
            'station_id'       => 'required|exists:stations,id',
            'code'             => 'required|string|max:100',
            'manufacturer'     => 'nullable|string|max:100',
            'model'            => 'nullable|string|max:100',
            'serial_number'    => 'nullable|string|max:100',
            'firmware_version' => 'nullable|string|max:50',
            'type'             => 'required|in:AC,DC',
            'max_power_kw'     => 'required|numeric|min:1',
            'connector_type'   => 'required|in:Type 2,CCS2,CHAdeMO',
        ]);

        if (!$this->canManageStation($request->station_id)) {
            return back()->with('error', 'عذراً، يمكنك إضافة شواحن في محطتك المخصصة فقط.');
        }

        $charger = Charger::create([
            'station_id'       => $request->station_id,
            'code'             => $request->code,
            'manufacturer'     => $request->manufacturer,
            'model'            => $request->model,
            'serial_number'    => $request->serial_number,
            'firmware_version' => $request->firmware_version,
            'type'             => $request->type,
            'max_power_kw'     => $request->max_power_kw,
            'status'           => 'Available',
        ]);

        Connector::create([
            'charger_id'       => $charger->id,
            'connector_number' => 1,
            'connector_type'   => $request->connector_type,
            'power_type'       => $request->type,
            'max_power_kw'     => $request->max_power_kw,
            'status'           => 'Available',
        ]);

        return back()->with('success', 'تمت إضافة الشاحن والمقبس للمحطة بنجاح.');
    }
}
