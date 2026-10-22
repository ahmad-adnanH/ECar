<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Vehicle;
use App\Models\Charger;
class ReservationController extends Controller
{
    /**
     * حساب الطاقة المطلوبة والمدة التقديرية قبل تأكيد الحجز
     */
    public function calculateEstimation(Request $request)
    {
        // 1. التحقق من صحة المدخلات
        $request->validate([
            'vehicle_id' => 'required|exists:vehicles,id',
            'charger_id' => 'required|exists:chargers,id',
            'current_soc' => 'required|numeric|min:0|max:99',
            'target_soc' => 'required|numeric|min:1|max:100|gt:current_soc', // يجب ألا يكون Target أقل من أو يساوي Current[cite: 15]
        ]);

        $vehicle = Vehicle::findOrFail($request->vehicle_id);
        $charger = Charger::findOrFail($request->charger_id);

        // 2. حساب القدرة الفعلية للشحن (Actual Power)[cite: 21]
        // نأخذ القيمة الأصغر بين قدرة الشاحن وقدرة السيارة حسب نوع التيار
        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;

        if (!$vehicleMaxPower) {
            return response()->json(['error' => 'السيارة لا تدعم هذا النوع من الشحن'], 400);
        }

        $actualPower = min($charger->max_power_kw, $vehicleMaxPower); //[cite: 3]

        // 3. حساب الطاقة المطلوبة[cite: 23]
        // Required Energy = Battery Capacity * (Target SOC - Current SOC) / 100
        $requiredEnergy = $vehicle->battery_capacity * ($request->target_soc - $request->current_soc) / 100;

        // 4. حساب وقت الشحن[cite: 23, 24]
        // Charging Time Hours = Required Energy / Actual Power
        $chargingTimeHours = $requiredEnergy / $actualPower;
        $estimatedDurationMin = ceil($chargingTimeHours * 60); // تحويل لساعات ثم لدقائق وتقريب للأعلى[cite: 24]

        // 5. حساب التكلفة التقديرية (اختياري للعرض للمستخدم)[cite: 25]
        $pricePerKwh = $charger->type === 'AC' ? 0.25 : 0.40; //[cite: 7]
        $estimatedCost = $requiredEnergy * $pricePerKwh;

        return response()->json([
            'success' => true,
            'data' => [
                'actual_power_kw' => $actualPower,
                'energy_required_kwh' => round($requiredEnergy, 2),
                'estimated_duration_min' => $estimatedDurationMin,
                'estimated_cost_usd' => round($estimatedCost, 2),
            ]
        ]);
    }


    /**
     * إنشاء الحجز الفعلي وحفظه في قاعدة البيانات
     */
   public function store(Request $request)
    {
        // 1. التحقق من المدخلات (بدون user_id)
        $request->validate([
            'vehicle_id' => 'required|exists:vehicles,id',
            'charger_id' => 'required|exists:chargers,id',
            'connector_id' => 'required|exists:connectors,id',
            'current_soc' => 'required|numeric|min:0|max:99',
            'target_soc' => 'required|numeric|min:1|max:100|gt:current_soc',
            'date' => 'required|date',
            'start_time' => 'required|date_format:H:i',
        ]);

        $vehicle = \App\Models\Vehicle::findOrFail($request->vehicle_id);

        // حماية إضافية: التأكد من أن السيارة تنتمي للمستخدم الحالي
        if ($vehicle->user_id !== auth()->id()) {
            return response()->json(['error' => 'غير مصرح لك باستخدام هذه السيارة'], 403);
        }

        $charger = \App\Models\Charger::findOrFail($request->charger_id);

        if ($charger->status !== 'Available') {
            return response()->json(['error' => 'الشاحن غير متاح حالياً'], 400);
        }

        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);

        $requiredEnergy = $vehicle->battery_capacity * ($request->target_soc - $request->current_soc) / 100;
        $chargingTimeHours = $requiredEnergy / $actualPower;
        $estimatedDurationMin = ceil($chargingTimeHours * 60);

        $startTime = \Carbon\Carbon::parse($request->date . ' ' . $request->start_time);
        $arrivalDeadline = $startTime->copy()->addMinutes(10);
        $estimatedEndTime = $startTime->copy()->addMinutes($estimatedDurationMin);

        // 5. إنشاء الحجز باستخدام auth()->id()
        $reservation = \App\Models\Reservation::create([
            'user_id' => auth()->id(), // استخراج معرف المستخدم بشكل آمن من التوكن
            'vehicle_id' => $request->vehicle_id,
            'station_id' => $charger->station_id,
            'charger_id' => $request->charger_id,
            'connector_id' => $request->connector_id,
            'date' => $request->date,
            'start_time' => $startTime->format('H:i:s'),
            'arrival_deadline' => $arrivalDeadline->format('H:i:s'),
            'current_soc_at_booking' => $request->current_soc,
            'target_soc' => $request->target_soc,
            'energy_required_kwh' => round($requiredEnergy, 2),
            'estimated_duration_min' => $estimatedDurationMin,
            'estimated_end_time' => $estimatedEndTime->format('H:i:s'),
            'status' => 'Confirmed',
        ]);

        $charger->update(['status' => 'Reserved']);

        return response()->json([
            'success' => true,
            'message' => 'تم إنشاء الحجز بنجاح',
            'data' => $reservation
        ], 201);
    }

    /**
     * عرض جميع الحجوزات (للمستخدم الحالي - هنا سنمرر user_id للتجربة)
     */
   public function index(Request $request)
    {
        // نجلب حجوزات المستخدم المصادق عليه فقط
        $reservations = \App\Models\Reservation::where('user_id', auth()->id())
                        ->with(['station', 'charger', 'vehicle'])
                        ->orderBy('date', 'desc')
                        ->orderBy('start_time', 'desc')
                        ->get();

        return response()->json([
            'success' => true,
            'data' => $reservations
        ]);
    }

    /**
     * عرض تفاصيل حجز محدد
     */


        public function show($id)
    {
        $reservation = \App\Models\Reservation::with(['station', 'charger', 'vehicle'])->findOrFail($id);

        // حماية: تأكد أن الحجز يعود لنفس المستخدم
        if ($reservation->user_id !== auth()->id()) {
            return response()->json(['error' => 'غير مصرح لك بعرض هذا الحجز'], 403);
        }

        // ... باقي الكود
        $reservation = \App\Models\Reservation::with(['station', 'charger', 'vehicle'])->findOrFail($id);

        return response()->json([
            'success' => true,

            'data' => $reservation


        ]);
    }

    /**
     * إلغاء الحجز وتطبيق قواعد الإلغاء المتأخر
     */
   public function cancel($id, Request $request)
    {
        $reservation = \App\Models\Reservation::findOrFail($id);

        // حماية: تأكد أن الحجز يعود لنفس المستخدم
        if ($reservation->user_id !== auth()->id()) {
            return response()->json(['error' => 'غير مصرح لك بإلغاء هذا الحجز'], 403);
        }
        $reservation = \App\Models\Reservation::findOrFail($id);

        if ($reservation->status !== 'Confirmed') {
            return response()->json(['error' => 'لا يمكن إلغاء الحجز لأنه ليس في حالة تأكيد (Confirmed)'], 400);
        }

        // دمج التاريخ والوقت لمعرفة وقت بداية الحجز
        $reservationDateTime = \Carbon\Carbon::parse($reservation->date . ' ' . $reservation->start_time);
        $now = \Carbon\Carbon::now();

        // حساب الفارق بالدقائق بين وقت الإلغاء وموعد الحجز
        $diffInMinutes = $now->diffInMinutes($reservationDateTime, false); // false لتمرير القيم السالبة

        if ($diffInMinutes < 0) {
            return response()->json(['error' => 'لا يمكن إلغاء الحجز لأن الموعد قد بدأ أو انقضى'], 400);
        }

        $reason = null;

        // تطبيق قاعدة الإلغاء المتأخر (أقل من 60 دقيقة)[cite: 13]
        if ($diffInMinutes < 60) {
            $reason = 'LateCancellation';
            // ملاحظة: هنا مستقبلاً عند إضافة حقل no_show_count لجدول المستخدمين سنقوم بزيادته
            // $reservation->user->increment('no_show_count');
        }

        // تحديث حالة الحجز[cite: 13]
        $reservation->update([
            'status' => 'Cancelled',
            'cancelled_by' => 'User',
            'cancellation_reason' => $reason,
            'cancelled_at' => $now,
        ]);

        // إعادة الشاحن إلى متاح (Available)[cite: 13]
        $charger = Charger::find($reservation->charger_id);
        if ($charger) {
            $charger->update(['status' => 'Available']);
        }

        return response()->json([
            'success' => true,
            'message' => 'تم إلغاء الحجز بنجاح',
            'cancellation_type' => $reason ?? 'Normal',
            'data' => $reservation
        ]);
    }
}

