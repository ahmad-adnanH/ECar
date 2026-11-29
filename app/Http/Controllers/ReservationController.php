<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Vehicle;
use App\Models\Charger;
use App\Models\Connector;
use App\Models\Reservation;
use App\Models\Station;
use App\Services\FCMService;
use Carbon\Carbon;

class ReservationController extends Controller
{
    /**
     * 1. فلترة الشواحن المناسبة للسيارة داخل المحطة واختيار أول شاحن تلقائياً
     */
    public function compatibleChargers(Request $request)
    {
        $request->validate([
            'station_id' => 'required|exists:stations,id',
            'vehicle_id' => 'required|exists:vehicles,id',
            'date'       => 'nullable|date',
            'start_time' => 'nullable|date_format:H:i',
        ]);

        $station = Station::findOrFail($request->station_id);
        if ($station->status !== 'Active') {
            return response()->json(['success' => false, 'message' => 'المحطة مغلقة أو تحت الصيانة حالياً'], 400);
        }

        $vehicle = Vehicle::findOrFail($request->vehicle_id);
        // استخراج المقابس المدعومة من السيارة (مثال: "Type 2, CCS2")
        $supportedConnectors = array_map('trim', explode(',', $vehicle->connectors));

        // جلب شواحن المحطة المتاحة والتي تحتوي على مقبس متوافق مع السيارة وقدرة مناسبة
        $chargers = Charger::where('station_id', $station->id)
            ->where('status', 'Available')
            ->get()
            ->filter(function ($charger) use ($vehicle, $supportedConnectors, $request) {
                // فحص دعم السيارة لنوع التيار AC أو DC
                $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
                if (!$vehicleMaxPower || $vehicleMaxPower <= 0) {
                    return false;
                }

                // فحص وجود مقبس متوافق على الشاحن
                $hasCompatibleConnector = Connector::where('charger_id', $charger->id)
                    ->whereIn('connector_type', $supportedConnectors)
                    ->where('status', 'Available')
                    ->exists();

                if (!$hasCompatibleConnector) {
                    return false;
                }

                // فحص عدم وجود حجز متداخل إذا تم تمرير التاريخ والوقت
                if ($request->filled(['date', 'start_time'])) {
                    $hasConflict = Reservation::where('charger_id', $charger->id)
                        ->where('date', $request->date)
                        ->where('status', 'Confirmed')
                        ->where('start_time', '<=', $request->start_time)
                        ->where('estimated_end_time', '>=', $request->start_time)
                        ->exists();

                    if ($hasConflict) {
                        return false;
                    }
                }

                return true;
            })->values();

        if ($chargers->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'لا يوجد شاحن مناسب ومتاح لسيارتك في هذه المحطة حالياً'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'auto_selected_charger' => $chargers->first(),
                'compatible_chargers'   => $chargers,
            ]
        ]);
    }

    /**
     * 2. حساب الطاقة المطلوبة والمدة التقديرية قبل تأكيد الحجز
     */
    public function calculateEstimation(Request $request)
    {
        $request->validate([
            'vehicle_id'  => 'required|exists:vehicles,id',
            'charger_id'  => 'required|exists:chargers,id',
            'current_soc' => 'required|numeric|min:0|max:99',
            'target_soc'  => 'required|numeric|min:1|max:100|gt:current_soc',
        ]);

        $vehicle = Vehicle::findOrFail($request->vehicle_id);
        $charger = Charger::findOrFail($request->charger_id);

        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;

        if (!$vehicleMaxPower || $vehicleMaxPower <= 0) {
            return response()->json(['success' => false, 'message' => 'السيارة لا تدعم هذا النوع من الشحن'], 400);
        }

        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);
        $requiredEnergy = $vehicle->battery_capacity * ($request->target_soc - $request->current_soc) / 100;

        $chargingTimeHours = $requiredEnergy / $actualPower;
        $estimatedDurationMin = ceil($chargingTimeHours * 60);

        $pricePerKwh = $charger->type === 'AC' ? 0.25 : 0.40;
        $estimatedCost = $requiredEnergy * $pricePerKwh;

        return response()->json([
            'success' => true,
            'data' => [
                'actual_power_kw'        => $actualPower,
                'energy_required_kwh'    => round($requiredEnergy, 2),
                'estimated_duration_min' => $estimatedDurationMin,
                'estimated_cost_usd'     => round($estimatedCost, 2),
            ]
        ]);
    }

    /**
     * 3. إنشاء الحجز الفعلي وحفظه في قاعدة البيانات
     */
    public function store(Request $request)
    {
        $user = auth()->user();

        // التحقق من عداد الغياب (3 حالات متتالية = حظر الحجز)
        if ($user->no_show_count >= 3) {
            return response()->json([
                'success' => false,
                'message' => 'تم إيقاف القدرة على إنشاء حجوزات جديدة لتجاوزك 3 حالات غياب أو إلغاء متأخر متتالية. يرجى التواصل مع الإدارة لإعادة التفعيل.'
            ], 403);
        }

        $request->validate([
            'vehicle_id'   => 'required|exists:vehicles,id',
            'charger_id'   => 'required|exists:chargers,id',
            'connector_id' => 'required|exists:connectors,id',
            'current_soc'  => 'required|numeric|min:0|max:99',
            'target_soc'   => 'required|numeric|min:1|max:100|gt:current_soc',
            'date'         => 'required|date',
            'start_time'   => 'required|date_format:H:i',
        ]);

        $vehicle = Vehicle::findOrFail($request->vehicle_id);
        if ($vehicle->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => 'غير مصرح لك باستخدام هذه السيارة'], 403);
        }

        $charger = Charger::with('station')->findOrFail($request->charger_id);
        if ($charger->station && $charger->station->status !== 'Active') {
            return response()->json(['success' => false, 'message' => 'المحطة غير متاحة للحجز حالياً'], 400);
        }

        if (in_array($charger->status, ['OutOfService', 'Out of Service', 'Maintenance', 'Busy', 'Charging Completed'])) {
            return response()->json(['success' => false, 'message' => 'الشاحن غير متاح حالياً'], 400);
        }

        // التحقق من توافق المقبس (Connector Compatibility)
        $connector = Connector::where('id', $request->connector_id)
            ->where('charger_id', $charger->id)
            ->first();

        if (!$connector) {
            return response()->json(['success' => false, 'message' => 'المقبس المختار لا يتبع لهذا الشاحن'], 400);
        }

        $supportedConnectors = array_map('trim', explode(',', $vehicle->connectors));
        if (!in_array($connector->connector_type, $supportedConnectors)) {
            return response()->json([
                'success' => false,
                'message' => "السيارة لا تدعم مقبس {$connector->connector_type}"
            ], 400);
        }

        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        if (!$vehicleMaxPower || $vehicleMaxPower <= 0) {
            return response()->json(['success' => false, 'message' => 'السيارة لا تدعم قدرة هذا الشاحن'], 400);
        }

        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);
        $requiredEnergy = $vehicle->battery_capacity * ($request->target_soc - $request->current_soc) / 100;
        $chargingTimeHours = $requiredEnergy / $actualPower;
        $estimatedDurationMin = ceil($chargingTimeHours * 60);

        $startTime = Carbon::parse($request->date . ' ' . $request->start_time);
        $arrivalDeadline = $startTime->copy()->addMinutes(10);
        $estimatedEndTime = $startTime->copy()->addMinutes($estimatedDurationMin);

        // منع تداخل الحجوزات لنفس الشاحن في نفس الفترة الزمنية
        $overlapping = Reservation::where('charger_id', $charger->id)
            ->where('date', $request->date)
            ->where('status', 'Confirmed')
            ->where(function ($query) use ($startTime, $estimatedEndTime) {
                $query->whereBetween('start_time', [$startTime->format('H:i:s'), $estimatedEndTime->format('H:i:s')])
                      ->orWhereBetween('estimated_end_time', [$startTime->format('H:i:s'), $estimatedEndTime->format('H:i:s')])
                      ->orWhere(function ($q) use ($startTime, $estimatedEndTime) {
                          $q->where('start_time', '<=', $startTime->format('H:i:s'))
                            ->where('estimated_end_time', '>=', $estimatedEndTime->format('H:i:s'));
                      });
            })
            ->exists();

        if ($overlapping) {
            return response()->json(['success' => false, 'message' => 'يوجد حجز آخر متداخل لنفس الشاحن في هذا الوقت'], 400);
        }

        $reservation = Reservation::create([
            'user_id'                => $user->id,
            'vehicle_id'             => $request->vehicle_id,
            'station_id'             => $charger->station_id,
            'charger_id'             => $request->charger_id,
            'connector_id'           => $request->connector_id,
            'date'                   => $request->date,
            'start_time'             => $startTime->format('H:i:s'),
            'arrival_deadline'       => $arrivalDeadline->format('H:i:s'),
            'current_soc_at_booking' => $request->current_soc,
            'target_soc'             => $request->target_soc,
            'energy_required_kwh'    => round($requiredEnergy, 2),
            'estimated_duration_min' => $estimatedDurationMin,
            'estimated_end_time'     => $estimatedEndTime->format('H:i:s'),
            'status'                 => 'Confirmed',
        ]);

        $charger->update(['status' => 'Reserved']);

        FCMService::sendAndSave(
            $user->id,
            'تأكيد الحجز',
            'تم تأكيد حجزك للشاحن بنجاح للموعد المحدد.',
            'ReservationConfirmed'
        );

        return response()->json([
            'success' => true,
            'message' => 'تم إنشاء الحجز بنجاح',
            'data'    => $reservation
        ], 201);
    }

    /**
     * 4. عرض جميع حجوزات المستخدم
     */
    public function index()
    {
        $reservations = Reservation::where('user_id', auth()->id())
            ->with(['station', 'charger', 'vehicle'])
            ->orderBy('date', 'desc')
            ->orderBy('start_time', 'desc')
            ->get();

        return response()->json(['success' => true, 'data' => $reservations]);
    }

    /**
     * 5. عرض تفاصيل حجز محدد
     */
    public function show($id)
    {
        $reservation = Reservation::with(['station', 'charger', 'vehicle'])->findOrFail($id);

        if ($reservation->user_id !== auth()->id() && !auth()->user()->hasAnyRole(['super-admin', 'station-manager'])) {
            return response()->json(['success' => false, 'message' => 'غير مصرح لك بعرض هذا الحجز'], 403);
        }

        return response()->json(['success' => true, 'data' => $reservation]);
    }

    /**
     * 6. إلغاء الحجز وتطبيق قواعد الإلغاء المتأخر وعداد الغياب
     */
    public function cancel($id)
    {
        $reservation = Reservation::findOrFail($id);
        $user = auth()->user();

        if ($reservation->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => 'غير مصرح لك بإلغاء هذا الحجز'], 403);
        }

        if ($reservation->status !== 'Confirmed') {
            return response()->json(['success' => false, 'message' => 'لا يمكن إلغاء الحجز لأنه ليس في حالة تأكيد'], 400);
        }

        $reservationDateTime = Carbon::parse($reservation->date . ' ' . $reservation->start_time);
        $now = Carbon::now();
        $diffInMinutes = $now->diffInMinutes($reservationDateTime, false);

        if ($diffInMinutes < 0) {
            return response()->json(['success' => false, 'message' => 'لا يمكن إلغاء الحجز لأن الموعد قد بدأ أو انقضى'], 400);
        }

        $reason = null;

        // إذا كان الإلغاء ضمن آخر ساعة (أقل من 60 دقيقة) يحسب LateCancellation ويزيد عداد الغياب
        if ($diffInMinutes < 60) {
            $reason = 'LateCancellation';
            $user->increment('no_show_count');
        }

        $reservation->update([
            'status'              => 'Cancelled',
            'cancelled_by'        => 'User',
            'cancellation_reason' => $reason,
            'cancelled_at'        => $now,
        ]);

        Charger::where('id', $reservation->charger_id)->update(['status' => 'Available']);

        FCMService::sendAndSave(
            $reservation->user_id,
            'إلغاء الحجز',
            'تم إلغاء حجزك بنجاح.',
            'ReservationCancelled'
        );

        return response()->json([
            'success'           => true,
            'message'           => 'تم إلغاء الحجز بنجاح',
            'cancellation_type' => $reason ?? 'Normal',
            'no_show_count'     => $user->fresh()->no_show_count,
            'data'              => $reservation
        ]);
    }

    /**
     * 7. تسجيل عدم الحضور (NoShow) أو التأخر > 10 دقائق (LateArrival) من قبل المدير أو النظام
     */
    public function markNoShow(Request $request, $id)
    {
        $reservation = Reservation::with('user')->findOrFail($id);

        if ($reservation->status !== 'Confirmed') {
            return response()->json(['success' => false, 'message' => 'الحجز ليس في حالة تأكيد'], 400);
        }

        $type = $request->input('type', 'NoShow'); // NoShow أو LateArrival

        if ($type === 'LateArrival') {
            $reservation->update([
                'status'              => 'Cancelled',
                'cancelled_by'        => 'Manager',
                'cancellation_reason' => 'LateArrival',
                'cancelled_at'        => Carbon::now(),
            ]);
        } else {
            $reservation->update([
                'status'       => 'NoShow',
                'cancelled_by' => 'System',
                'cancelled_at' => Carbon::now(),
            ]);
        }

        // زيادة عداد الغياب المتتالي للمستخدم
        if ($reservation->user) {
            $reservation->user->increment('no_show_count');
        }

        // تحرير الشاحن
        Charger::where('id', $reservation->charger_id)->update(['status' => 'Available']);

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث حالة الحجز إلى ' . $type . ' وتحرير الشاحن',
            'data'    => $reservation
        ]);
    }
}
