<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Reservation;
use App\Models\ChargingSession;
use App\Models\Charger;
use App\Models\User;
use Carbon\Carbon;
use App\Services\FCMService;

class ChargingSessionController extends Controller
{
    public function remoteStart($id)
    {
        $payload = [
            'status'  => 'Accepted',
            'message' => 'Start Charging Command Received'
        ];

        broadcast(new \App\Events\RemoteStartTransaction($id, $payload));

        return response()->json([
            'success' => true,
            'message' => "Command sent to charger $id successfully"
        ]);
    }

    /**
     * 1. بدء جلسة الشحن (تأكيد وصول المستخدم من قبل مدير المحطة)
     */
    public function start($reservationId)
    {
        $reservation = Reservation::with(['vehicle', 'charger', 'user'])->findOrFail($reservationId);

        if ($reservation->status !== 'Confirmed') {
            return response()->json(['success' => false, 'message' => 'لا يمكن بدء الشحن، الحجز ليس مؤكداً'], 400);
        }

        $charger = $reservation->charger;
        if (in_array($charger->status, ['OutOfService', 'Out of Service', 'Maintenance', 'Busy'])) {
            return response()->json(['success' => false, 'message' => 'لا يمكن بدء جلسة على شاحن مشغول أو خارج الخدمة'], 400);
        }

        $vehicle = $reservation->vehicle;
        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);

        if ($actualPower <= 0) {
            return response()->json(['success' => false, 'message' => 'القدرة الفعلية للشحن يجب أن تكون أكبر من صفر'], 400);
        }

        $session = ChargingSession::create([
            'reservation_id'       => $reservation->id,
            'actual_start_time'    => Carbon::now(),
            'current_soc'          => $reservation->current_soc_at_booking,
            'target_soc'           => $reservation->target_soc,
            'energy_delivered_kwh' => 0,
            'actual_power_kw'      => $actualPower,
            'charging_status'      => 'InProgress',
        ]);

        // تحديث حالة الشاحن إلى مشغول
        $charger->update(['status' => 'Busy']);

        // إعادة عداد الغياب المتتالي للمستخدم إلى صفر عند بدء جلسة ناجحة
        if ($reservation->user && $reservation->user->no_show_count > 0) {
            $reservation->user->update(['no_show_count' => 0]);
        }

        FCMService::sendAndSave(
            $reservation->user_id,
            'بدء الشحن',
            'بدأت جلسة الشحن الخاصة بمركبتك بنجاح.',
            'ChargingStarted'
        );

        return response()->json([
            'success' => true,
            'message' => 'تم بدء جلسة الشحن بنجاح',
            'data'    => $session
        ]);
    }

    /**
     * 2. محاكاة تقدم الشحن (تستدعى دورياً كل دقيقة)
     */
    public function simulate($sessionId)
    {
        $session = ChargingSession::with(['reservation.vehicle', 'reservation.charger'])->findOrFail($sessionId);

        if ($session->charging_status !== 'InProgress') {
            return response()->json(['success' => false, 'message' => 'الجلسة ليست قيد الشحن حالياً'], 400);
        }

        $vehicle = $session->reservation->vehicle;
        $charger = $session->reservation->charger;

        $startTime = Carbon::parse($session->actual_start_time);
        $now = Carbon::now();

        $elapsedSeconds = abs($now->diffInSeconds($startTime));
        $elapsedHours = $elapsedSeconds / 3600;

        // حساب أقصى طاقة مطلوبة للوصول إلى Target SOC لعدم تجاوزها
        $maxRequiredEnergy = $vehicle->battery_capacity * ($session->target_soc - $session->reservation->current_soc_at_booking) / 100;

        // الطاقة المضافة لا تتجاوز الطاقة المطلوبة للهدف
        $rawEnergyAdded = $session->actual_power_kw * $elapsedHours;
        $energyAdded = min($rawEnergyAdded, $maxRequiredEnergy);

        $socIncrease = ($energyAdded / $vehicle->battery_capacity) * 100;
        $newSoc = min($session->reservation->current_soc_at_booking + $socIncrease, $session->target_soc);

        $pricePerKwh = $charger->type === 'AC' ? 0.25 : 0.40;
        $currentCost = round($energyAdded * $pricePerKwh, 2);

        $session->update([
            'current_soc'          => round($newSoc, 2),
            'energy_delivered_kwh' => round($energyAdded, 2),
            'final_cost'           => $currentCost,
        ]);

        // عند الوصول إلى Target SOC: لا يوجد إيقاف تلقائي، بل تنبيه لمدير المحطة
        if ($newSoc >= $session->target_soc) {
            $message = 'السيارة وصلت إلى Target SOC - يرجى إيقاف الشحن من قبل مدير المحطة.';

            // إرسال تنبيه لمدير المحطة / الإدارة
            $managers = User::role(['station-manager', 'super-admin'])->pluck('id');
            foreach ($managers as $managerId) {
                FCMService::sendAndSave(
                    $managerId,
                    'وصول مركبة إلى Target SOC',
                    "المركبة في الجلسة #{$session->id} وصلت إلى نسبة {$session->target_soc}% - يرجى إيقاف الشحن.",
                    'TargetReached'
                );
            }
        } else {
            $message = 'جاري الشحن...';
        }

        return response()->json([
            'success'            => true,
            'message'            => $message,
            'needs_manager_stop' => $newSoc >= $session->target_soc,
            'data'               => $session
        ]);
    }

    /**
     * شاشة خاصة للمدير: عرض الجلسات التي وصلت للهدف وتحتاج إيقاف (Need Manager Stop)
     */
    public function sessionsNeedingStop()
    {
        $sessions = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.charger', 'reservation.station'])
            ->where('charging_status', 'InProgress')
            ->whereColumn('current_soc', '>=', 'target_soc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $sessions
        ]);
    }

    /**
     * 3. إيقاف الشحن يدوياً من قبل مدير المحطة
     */
    public function stop($sessionId, Request $request)
    {
        $session = ChargingSession::with(['reservation.charger', 'reservation.station', 'reservation'])->findOrFail($sessionId);

        if ($session->charging_status !== 'InProgress') {
            return response()->json(['success' => false, 'message' => 'الجلسة منتهية بالفعل'], 400);
        }

        $now = Carbon::now();
        $charger = $session->reservation->charger;
        $pricePerKwh = $charger->type === 'AC' ? 0.25 : 0.40;

        $energyCost = $session->energy_delivered_kwh * $pricePerKwh;

        $session->update([
            'charging_status'       => 'Completed',
            'actual_end_time'       => $now,
            'session_end_reason'    => $request->input('reason', 'TargetReached'), // TargetReached | ManagerStop | UserStop
            'grace_period_end_time' => $now->copy()->addMinutes(10),
            'final_cost'            => round($energyCost, 2),
        ]);

        $session->reservation->update(['status' => 'Completed']);

        // يبقى الشاحن بحالة Charging Completed وليس Available حتى تغادر السيارة
        $charger->update(['status' => 'Charging Completed']);

        FCMService::sendAndSave(
            $session->reservation->user_id,
            'اكتملت جلسة الشحن',
            'اكتملت جلسة الشحن. يرجى تحريك سيارتك خلال فترة السماح (10 دقائق) لتجنب رسوم التأخير.',
            'ChargingCompleted'
        );

        return response()->json([
            'success' => true,
            'message' => 'تم إيقاف الشحن وبدأت فترة السماح (10 دقائق)',
            'data'    => $session
        ]);
    }

    /**
     * 4. تأكيد مغادرة السيارة (حساب Overstay)
     */
    public function departure($sessionId)
    {
        $session = ChargingSession::with('reservation.charger')->findOrFail($sessionId);

        if ($session->charging_status !== 'Completed') {
            return response()->json(['success' => false, 'message' => 'يجب إيقاف الشحن أولاً قبل تأكيد المغادرة'], 400);
        }
        if ($session->vacated_at !== null) {
            return response()->json(['success' => false, 'message' => 'تم تأكيد مغادرة السيارة مسبقاً'], 400);
        }

        $now = Carbon::now();
        $gracePeriodEnd = Carbon::parse($session->grace_period_end_time);
        $overstayFee = 0;
        $overstayMinutes = 0;

        if ($now->greaterThan($gracePeriodEnd)) {
            $overstayMinutes = $gracePeriodEnd->diffInMinutes($now);
            $feePeriods = ceil($overstayMinutes / 5);
            $overstayFee = $feePeriods * 5000;
        }

        $finalCost = $session->final_cost + $overstayFee;

        $session->update([
            'vacated_at'           => $now,
            'overstay_fee_accrued' => $overstayFee,
            'final_cost'           => round($finalCost, 2),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'تم تأكيد مغادرة السيارة وحساب التكلفة النهائية. يرجى إتمام الدفع لتحرير الشاحن.',
            'data'    => [
                'session_id'       => $session->id,
                'overstay_minutes' => $overstayMinutes,
                'overstay_fee'     => $overstayFee,
                'final_cost'       => round($finalCost, 2)
            ]
        ]);
    }

    /**
     * 5. سجل جلسات الشحن للمستخدم (Charging History)
     */
    public function history(Request $request)
    {
        $query = ChargingSession::whereHas('reservation', function ($q) {
            $q->where('user_id', auth()->id());
        })->with(['reservation.station', 'reservation.charger', 'reservation.vehicle']);

        if ($request->filled('from_date')) {
            $query->whereDate('actual_start_time', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('actual_start_time', '<=', $request->to_date);
        }

        return response()->json([
            'success' => true,
            'data'    => $query->orderBy('actual_start_time', 'desc')->get()
        ]);
    }
}
