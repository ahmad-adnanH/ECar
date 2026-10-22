<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Reservation;
use App\Models\ChargingSession;
use App\Models\Charger;
use Carbon\Carbon;

class ChargingSessionController extends Controller
{
    /**
     * 1. بدء جلسة الشحن (تأكيد وصول المستخدم)
     */
    public function remoteStart($id)
    {
        $payload = [
            'status' => 'Accepted',
            'message' => 'Start Charging Command Received'
        ];

        // إرسال الحدث إلى Pusher
        broadcast(new \App\Events\RemoteStartTransaction($id, $payload));

        return response()->json([
            'message' => "Command sent to charger $id successfully"
        ]);
    }
    
    public function start($reservationId)
    {
        $reservation = Reservation::with(['vehicle', 'charger'])->findOrFail($reservationId);

        if ($reservation->status !== 'Confirmed') {
            return response()->json(['error' => 'لا يمكن بدء الشحن، الحجز ليس مؤكداً'], 400);
        }

        // حساب القدرة الفعلية مجدداً للتأكيد[cite: 21]
        $vehicle = $reservation->vehicle;
        $charger = $reservation->charger;
        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);

        // إنشاء جلسة الشحن[cite: 10]
        $session = ChargingSession::create([
            'reservation_id' => $reservation->id,
            'actual_start_time' => Carbon::now(),
            'current_soc' => $reservation->current_soc_at_booking,
            'target_soc' => $reservation->target_soc,
            'energy_delivered_kwh' => 0,
            'actual_power_kw' => $actualPower,
            'charging_status' => 'InProgress',
        ]);

        // تحديث حالة الشاحن إلى مشغول[cite: 38] (Busy حسب ملفات الـ Database)
        $charger->update(['status' => 'Busy']);
        // يمكننا أيضاً تحديث حالة الحجز إلى Active أو تركه Confirmed حتى الانتهاء

        return response()->json([
            'success' => true,
            'message' => 'تم بدء جلسة الشحن بنجاح',
            'data' => $session
        ]);
    }

    /**
     * 2. محاكاة تقدم الشحن (تستدعى دورياً كل دقيقة مثلاً)
     */
    public function simulate($sessionId)
    {
        $session = ChargingSession::with('reservation.vehicle')->findOrFail($sessionId);

        if ($session->charging_status !== 'InProgress') {
            return response()->json(['error' => 'الجلسة ليست قيد الشحن حالياً'], 400);
        }

        $vehicle = $session->reservation->vehicle;
$vehicle = $session->reservation->vehicle;

        $startTime = \Carbon\Carbon::parse($session->actual_start_time);
        $now = \Carbon\Carbon::now();

        // حساب الزمن المنقضي بالثواني مع منع القيم السالبة (Timezone Fix)
        $elapsedSeconds = abs($now->diffInSeconds($startTime));
        $elapsedHours = $elapsedSeconds / 3600;

        // حساب الطاقة المضافة (Energy Added = Power * Time)
        $energyAdded = $session->actual_power_kw * $elapsedHours;

        // حساب الزيادة في نسبة الشحن
        $socIncrease = ($energyAdded / $vehicle->battery_capacity) * 100;

        // نسبة الشحن الجديدة (تتوقف نظرياً عند الهدف)
        $newSoc = min($session->reservation->current_soc_at_booking + $socIncrease, $session->target_soc);

        // تحديث الجلسة
        $session->update([
            'current_soc' => round($newSoc, 2),
            'energy_delivered_kwh' => round($energyAdded, 2),

        ]);

        // تنبيه المدير عند الوصول للهدف (بدون إيقاف تلقائي)[cite: 4, 13]
        if ($newSoc >= $session->target_soc) {
            // TODO: إرسال إشعار FCM لمدير المحطة لإيقاف الشحن يدوياً
            $message = 'السيارة وصلت إلى Target SOC - يرجى إيقاف الشحن.';
        } else {
            $message = 'جاري الشحن...';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $session
        ]);
    }

    /**
     * 3. إيقاف الشحن يدوياً من قبل المدير
     */
    public function stop($sessionId, Request $request)
    {
        $session = ChargingSession::with(['reservation.charger', 'reservation.station'])->findOrFail($sessionId);

        if ($session->charging_status !== 'InProgress') {
            return response()->json(['error' => 'الجلسة منتهية بالفعل'], 400);
        }

        $now = Carbon::now();
        $charger = $session->reservation->charger;
        $pricePerKwh = $charger->type === 'AC' ? 0.25 : 0.40; //[cite: 7]

        // التكلفة الأساسية للطاقة المستهلكة[cite: 5]
        $energyCost = $session->energy_delivered_kwh * $pricePerKwh;

        // تحديث الجلسة وتسجيل وقت الانتهاء وفترة السماح[cite: 4, 5, 10]
        $session->update([
            'charging_status' => 'Completed',
            'actual_end_time' => $now,
            'session_end_reason' => $request->input('reason', 'TargetReached'), // ManagerStop, UserStop, TargetReached
            'grace_period_end_time' => $now->copy()->addMinutes(10), // فترة سماح 10 دقائق[cite: 5]
            'final_cost' => round($energyCost, 2), // السعر المبدئي قبل رسوم التأخير إن وجدت
        ]);

        // تحديث حالة الحجز
        $session->reservation->update(['status' => 'Completed']);

        // جلب المستخدم صاحب الحجز
        $user = $session->reservation->user;

        // إرسال الإشعار للمستخدم
        if ($user) {
            $notification = new \App\Notifications\SessionCompletedNotification($session);
            $user->notify($notification);

            // استدعاء إرسال FCM إذا كان لدى المستخدم توكن
            if ($user->device_token) {
                $notification->sendFcmNotification($user->device_token);
            }
        }

        // تحديث الشاحن ليبقى مشغولاً بالسيارة حتى تغادر[cite: 26]
        $charger->update(['status' => 'Charging Completed']);

        return response()->json([
            'success' => true,
            'message' => 'تم إيقاف الشحن وبدأت فترة السماح (10 دقائق)',
            'data' => $session
        ]);
    }
    /**
     * 4. تأكيد مغادرة السيارة (حساب Overstay وتحرير الشاحن)
     */
    public function departure($sessionId)
    {
        $session = ChargingSession::with('reservation.charger')->findOrFail($sessionId);

        // التأكد من أن الشحن مكتمل ولم يتم تأكيد المغادرة مسبقاً
        if ($session->charging_status !== 'Completed') {
            return response()->json(['error' => 'يجب إيقاف الشحن أولاً قبل تأكيد المغادرة'], 400);
        }
        if ($session->vacated_at !== null) {
            return response()->json(['error' => 'تم تأكيد مغادرة السيارة مسبقاً'], 400);
        }

        $now = \Carbon\Carbon::now();
        $gracePeriodEnd = \Carbon\Carbon::parse($session->grace_period_end_time);
        $overstayFee = 0;

        // حساب رسوم التأخير إذا تجاوز المستخدم فترة السماح[cite: 5, 11]
        if ($now->greaterThan($gracePeriodEnd)) {
            $overstayMinutes = $gracePeriodEnd->diffInMinutes($now); // حساب الدقائق بعد فترة السماح

            // 5,000 ل.س لكل 5 دقائق تأخير[cite: 11]
            $feePeriods = ceil($overstayMinutes / 5); // نقرب للأعلى لضمان احتساب أي جزء من الـ 5 دقائق
            $overstayFee = $feePeriods * 5000;
        }

        // حساب التكلفة النهائية = تكلفة الطاقة (المحسوبة سابقاً) + رسوم التأخير[cite: 5, 11]
        $finalCost = $session->final_cost + $overstayFee;

        // تسجيل وقت المغادرة والرسوم النهائية[cite: 10]
        $session->update([
            'vacated_at' => $now,
            'overstay_fee_accrued' => $overstayFee,
            'final_cost' => $finalCost,
        ]);

        // تحرير الشاحن ليصبح متاحاً للسيارات الأخرى[cite: 5]
        $session->reservation->charger->update(['status' => 'Available']);

        return response()->json([
            'success' => true,
            'message' => 'تم تأكيد المغادرة وتحرير الشاحن بنجاح',
            'data' => [
                'session_id' => $session->id,
                'overstay_minutes' => $overstayMinutes ?? 0,
                'overstay_fee' => $overstayFee,
                'final_cost' => $finalCost
            ]
        ]);

    }
}
