<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Charger;
use App\Models\Connector;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\FCMService;
use App\Traits\ApiPortalHelpers;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReservationApiController extends Controller
{
    use ApiPortalHelpers;

    public function compatibleChargers(Request $request)
    {
        $request->validate([
            'vehicle_id' => 'required|exists:vehicles,id',
            'station_id' => 'required|exists:stations,id',
            'date'       => 'nullable|date',
            'start_time' => 'nullable',
        ]);

        $station = Station::findOrFail($request->station_id);
        if ($station->status !== 'Active') {
            return $this->errorResponse('المحطة مغلقة أو تحت الصيانة حالياً.', 400);
        }

        $vehicle = Vehicle::where('user_id', $request->user()->id)->findOrFail($request->vehicle_id);
        $supportedConnectors = array_map('trim', explode(',', $vehicle->connectors));

        $compatible = Charger::with('connectors')
            ->where('station_id', $request->station_id)
            ->whereNotIn('status', ['Maintenance', 'OutOfService', 'Out of Service'])
            ->get()
            ->filter(function ($charger) use ($vehicle, $supportedConnectors, $request) {
                $maxP = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
                if (!$maxP || $maxP <= 0) {
                    return false;
                }

                $hasConn = Connector::where('charger_id', $charger->id)
                    ->whereIn('connector_type', $supportedConnectors)
                    ->where('status', 'Available')
                    ->exists();

                if (!$hasConn) {
                    return false;
                }

                if ($request->filled(['date', 'start_time'])) {
                    $checkTime = Carbon::parse($request->start_time)->format('H:i:s');
                    $targetDateTime = Carbon::parse($request->date . ' ' . $request->start_time);

                    if (in_array($charger->status, ['Busy', 'Charging Completed']) && $targetDateTime->isToday() && $targetDateTime->lte(Carbon::now()->addMinutes(30))) {
                        return false;
                    }

                    $hasConflict = Reservation::where('charger_id', $charger->id)
                        ->where('date', $request->date)
                        ->where('status', 'Confirmed')
                        ->where('start_time', '<=', $checkTime)
                        ->where('estimated_end_time', '>', $checkTime)
                        ->exists();

                    if ($hasConflict) {
                        return false;
                    }
                } elseif (in_array($charger->status, ['Busy', 'Charging Completed'])) {
                    return false;
                }

                return true;
            })->values();

        return $this->successResponse('تم جلب الشواحن المتوافقة مع المركبة.', [
            'auto_selected_charger' => $compatible->first(),
            'compatible_chargers'   => $compatible,
        ]);
    }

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
        $pricing = $this->getPricingSettings();

        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        if (!$vehicleMaxPower || $vehicleMaxPower <= 0) {
            return $this->errorResponse('السيارة لا تدعم هذا النوع من الشحن.', 400);
        }

        $actualPower = round((float) min((float) $charger->max_power_kw, (float) $vehicleMaxPower), 2);
        $socDiff = $request->target_soc - $request->current_soc;
        $requiredEnergy = round(($vehicle->battery_capacity * $socDiff) / 100, 2);
        $estimatedMinutes = (int) ceil(($requiredEnergy / max($actualPower, 1)) * 60);
        $pricePerKwh = $charger->type === 'AC' ? $pricing->ac_price_syp : $pricing->dc_price_syp;
        $estimatedCostSyp = round($requiredEnergy * $pricePerKwh, 0);

        return $this->successResponse('تم حساب تقديرات الطاقة والوقت والتكلفة.', [
            'actual_power_kw'        => $actualPower,
            'energy_required_kwh'    => $requiredEnergy,
            'estimated_duration_min' => $estimatedMinutes,
            'estimated_cost_syp'     => $estimatedCostSyp,
        ]);
    }

    public function reservations(Request $request)
    {
        $reservations = Reservation::with(['station', 'charger', 'vehicle'])
            ->where('user_id', $request->user()->id)
            ->orderBy('date', 'desc')
            ->orderBy('start_time', 'desc')
            ->get();

        return $this->successResponse('تم جلب سجل الحجوزات بنجاح.', $reservations);
    }

    public function showReservation(Request $request, $id)
    {
        $this->syncRealTimeSessions();
        $reservation = Reservation::with(['station', 'charger', 'vehicle', 'session'])
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        return $this->successResponse('تم جلب تفاصيل الحجز.', $reservation);
    }

    public function storeReservation(Request $request)
    {
        $user = $request->user();

        if ($this->getConsecutiveNoShowCount($user->id) >= 3) {
            return $this->errorResponse('تم إيقاف الحجز لحسابك لتجاوزك 3 حالات غياب أو إلغاء متأخر متتالية. يرجى التواصل مع مدير المحطة لإعادة التفعيل.', 403);
        }

        $request->validate([
            'vehicle_id'  => 'required|exists:vehicles,id',
            'charger_id'  => 'required|exists:chargers,id',
            'current_soc' => 'required|numeric|min:0|max:99',
            'target_soc'  => 'required|numeric|min:1|max:100|gt:current_soc',
            'date'        => 'required|date',
            'start_time'  => 'required',
        ]);

        $vehicle = Vehicle::where('user_id', $user->id)->findOrFail($request->vehicle_id);
        $charger = Charger::with('station')->findOrFail($request->charger_id);

        if ($charger->station && $charger->station->status !== 'Active') {
            return $this->errorResponse('المحطة مغلقة أو تحت الصيانة حالياً.', 400);
        }

        if (in_array($charger->status, ['Maintenance', 'OutOfService', 'Out of Service'])) {
            return $this->errorResponse('الشاحن المختار خارج الخدمة أو تحت الصيانة حالياً.', 400);
        }

        $supportedConnectors = array_map('trim', explode(',', $vehicle->connectors));
        $connector = Connector::where('charger_id', $charger->id)
            ->whereIn('connector_type', $supportedConnectors)
            ->first();

        if (!$connector) {
            return $this->errorResponse('مقبس هذا الشاحن غير مدعوم من سيارتك.', 400);
        }

        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        if (!$vehicleMaxPower || $vehicleMaxPower <= 0) {
            return $this->errorResponse('سيارتك لا تدعم قدرة هذا الشاحن.', 400);
        }

        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);
        $socDifference = $request->target_soc - $request->current_soc;
        $requiredEnergy = ($vehicle->battery_capacity * $socDifference) / 100;
        $estimatedDurationMin = (int) ceil(($requiredEnergy / $actualPower) * 60);

        $startTime = Carbon::parse($request->date . ' ' . $request->start_time);
        $arrivalDeadline = $startTime->copy()->addMinutes(10);
        $estimatedEndTime = $startTime->copy()->addMinutes($estimatedDurationMin);

        if (in_array($charger->status, ['Busy', 'Charging Completed']) && $startTime->isToday() && $startTime->lte(Carbon::now()->addMinutes(30))) {
            return $this->errorResponse('الشاحن مشغول حالياً بجلسة شحن نشطة.', 400);
        }

        $startStr = $startTime->format('H:i:s');
        $endStr   = $estimatedEndTime->format('H:i:s');

        $overlappingCharger = Reservation::where('charger_id', $charger->id)
            ->where('date', $request->date)
            ->where('status', 'Confirmed')
            ->where('start_time', '<', $endStr)
            ->where('estimated_end_time', '>', $startStr)
            ->exists();

        if ($overlappingCharger) {
            return $this->errorResponse('يوجد حجز متداخل على نفس الشاحن في هذا الوقت.', 422);
        }

        $overlappingUser = Reservation::where('user_id', $user->id)
            ->where('date', $request->date)
            ->where('status', 'Confirmed')
            ->where('start_time', '<', $endStr)
            ->where('estimated_end_time', '>', $startStr)
            ->exists();

        if ($overlappingUser) {
            return $this->errorResponse('لديك حجز آخر مؤكد ومتداخل في نفس الفترة الزمنية (BR-002).', 422);
        }

        $reservation = Reservation::create([
            'user_id'                => $user->id,
            'vehicle_id'             => $vehicle->id,
            'station_id'             => $charger->station_id,
            'charger_id'             => $charger->id,
            'connector_id'           => $connector->id,
            'date'                   => $request->date,
            'start_time'             => $startStr,
            'arrival_deadline'       => $arrivalDeadline->format('H:i:s'),
            'current_soc_at_booking' => $request->current_soc,
            'target_soc'             => $request->target_soc,
            'energy_required_kwh'    => round($requiredEnergy, 2),
            'estimated_duration_min' => $estimatedDurationMin,
            'estimated_end_time'     => $endStr,
            'status'                 => 'Confirmed',
        ]);

        if ($charger->status === 'Available') {
            $charger->update(['status' => 'Reserved']);
        }

        FCMService::sendAndSave(
            $user->id,
            '📅 تأكيد حجز الشحن',
            "تم تأكيد حجزك في محطة ({$charger->station->name}) على الشاحن ({$charger->code}) بتاريخ {$request->date} الساعة {$startTime->format('H:i')}.",
            'ReservationConfirmed',
            true
        );

        return $this->successResponse('تم تأكيد الحجز بنجاح.', $reservation, 201);
    }

    public function cancelReservation(Request $request, $id)
    {
        $user = $request->user();
        $reservation = Reservation::where('user_id', $user->id)->findOrFail($id);

        if ($reservation->status !== 'Confirmed') {
            return $this->errorResponse('لا يمكن إلغاء هذا الحجز.', 400);
        }

        $reservationDateTime = Carbon::parse($reservation->date . ' ' . $reservation->start_time);
        $diffInMinutes = Carbon::now()->diffInMinutes($reservationDateTime, false);

        if ($diffInMinutes < 0) {
            return $this->errorResponse('لا يمكن إلغاء الحجز لأن موعده قد بدأ أو انقضى.', 400);
        }

        $reason = ($diffInMinutes < 60) ? 'LateCancellation' : null;
        if ($reason === 'LateCancellation') {
            $user->increment('no_show_count');
        }

        $reservation->update([
            'status'              => 'Cancelled',
            'cancelled_by'        => 'User',
            'cancellation_reason' => $reason,
            'cancelled_at'        => Carbon::now(),
        ]);

        $this->releaseChargerIfNoOtherBookings((int) $reservation->charger_id);

        FCMService::sendAndSave(
            $user->id,
            'إلغاء الحجز',
            'تم إلغاء حجزك بنجاح.',
            'ReservationCancelled',
            true
        );

        return $this->successResponse('تم إلغاء الحجز بنجاح.', [
            'reservation'       => $reservation,
            'cancellation_type' => $reason ?? 'Normal',
            'no_show_count'     => $this->getConsecutiveNoShowCount($user->id),
        ]);
    }

    public function markNoShow(Request $request, $reservationId)
    {
        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'reservations.update')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $reservation = Reservation::with('user')->findOrFail($reservationId);
        if (!$this->canManageStation($user, $reservation->station_id)) {
            return $this->errorResponse('عذراً، لا تملك صلاحية تعديل حجوزات محطة أخرى.', 403);
        }

        if ($reservation->status !== 'Confirmed') {
            return $this->errorResponse('الحجز ليس في حالة تأكيد.', 400);
        }

        $type = $request->input('type', 'NoShow');
        $reservation->update([
            'status'              => $type === 'LateArrival' ? 'Cancelled' : 'NoShow',
            'cancelled_by'        => 'Manager',
            'cancellation_reason' => $type,
            'cancelled_at'        => Carbon::now(),
        ]);

        if ($reservation->user) {
            $reservation->user->increment('no_show_count');
        }

        $this->releaseChargerIfNoOtherBookings((int) $reservation->charger_id);

        return $this->successResponse("تم تسجيل ({$type}) وتحرير الشاحن.", $reservation);
    }

    public function resetUserNoShow(Request $request, $userId)
    {
        if (!$this->isManagerOrAdmin($request->user()) && !$this->hasAdminPermission($request->user(), 'users.update')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        Reservation::where('user_id', $userId)
            ->whereIn('status', ['NoShow', 'Cancelled'])
            ->update(['status' => 'Cancelled', 'cancellation_reason' => 'ResetByAdmin']);

        User::where('id', $userId)->update(['no_show_count' => 0]);

        return $this->successResponse('تم تصفير عداد الغياب المتتالي وإعادة تفعيل المستخدم بنجاح.', [
            'user_id'       => (int) $userId,
            'no_show_count' => 0,
        ]);
    }
}
