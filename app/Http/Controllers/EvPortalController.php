<?php

namespace App\Http\Controllers;

use App\Models\Charger;
use App\Models\ChargingSession;
use App\Models\Connector;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Report;
use App\Models\Reservation;
use App\Models\Review;
use App\Models\Station;
use App\Models\Vehicle;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\FCMService;
use App\Traits\PortalHelpers;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class EvPortalController extends Controller
{
    use PortalHelpers;

    public function userPortal(Request $request)
    {
        $this->syncRealTimeSessions();

        if (
            $this->isManagerOrSuperAdmin() &&
            !$request->has('page') &&
            !$request->has('vehicle_id') &&
            !$request->has('station_id') &&
            !$request->boolean('preview_driver')
        ) {
            return redirect()->route('dashboard');
        }

        $user = auth()->user();

        if ($request->get('page') === 'notifications') {
            Notification::where('user_id', $user->id)
                ->where(function ($q) {
                    $q->where('is_read', false)->orWhereNull('is_read');
                })
                ->update([
                    'is_read' => true,
                    'read_at' => now(),
                ]);
        }

        $user->no_show_count = $this->getConsecutiveNoShowCount($user->id);

        $vehicles = Vehicle::where('user_id', $user->id)->get();
        $stations = Station::with('chargers')->where('status', 'Active')->get();
        $wallet = Wallet::firstOrCreate(['user_id' => $user->id], ['balance' => 0]);

        $reservations = Reservation::with(['station', 'charger', 'vehicle'])
            ->where('user_id', $user->id)
            ->orderBy('date', 'desc')
            ->orderBy('start_time', 'desc')
            ->get();

        $paidSessionIds = Payment::where('user_id', $user->id)
            ->where('status', 'Paid')
            ->pluck('session_id')
            ->toArray();

        $activeSession = ChargingSession::with(['reservation.station', 'reservation.charger', 'reservation.vehicle'])
            ->whereHas('reservation', function ($q) use ($user) {
                $q->where('user_id', $user->id);
            })
            ->where(function ($q) use ($paidSessionIds) {
                $q->where('charging_status', 'InProgress')
                  ->orWhereNotIn('id', $paidSessionIds);
            })
            ->latest()
            ->first();

        $compatibleChargers = collect();
        $autoSelectedCharger = null;

        if ($request->filled(['vehicle_id', 'station_id'])) {
            $selectedVehicle = Vehicle::where('user_id', $user->id)->find($request->vehicle_id);
            if ($selectedVehicle) {
                $supportedConnectors = array_map('trim', explode(',', $selectedVehicle->connectors));

                $compatibleChargers = Charger::where('station_id', $request->station_id)
                    ->whereNotIn('status', ['Maintenance', 'OutOfService', 'Out of Service'])
                    ->get()
                    ->filter(function ($charger) use ($selectedVehicle, $supportedConnectors) {
                        $maxP = $charger->type === 'AC' ? $selectedVehicle->ac_max : $selectedVehicle->dc_max;
                        if (!$maxP || $maxP <= 0) {
                            return false;
                        }

                        return Connector::where('charger_id', $charger->id)
                            ->whereIn('connector_type', $supportedConnectors)
                            ->where('status', 'Available')
                            ->exists();
                    })->values();

                $autoSelectedCharger = $compatibleChargers->first();
            }
        }

        return view('user.app', compact(
            'user',
            'vehicles',
            'stations',
            'wallet',
            'reservations',
            'activeSession',
            'compatibleChargers',
            'autoSelectedCharger'
        ));
    }

    public function storeVehicle(Request $request)
    {
        $request->validate([
            'manufacturer'     => 'required|string|max:255',
            'model'            => 'required|string|max:255',
            'year'             => 'nullable|integer',
            'battery_capacity' => 'required|numeric|min:1',
            'ac_max'           => 'nullable|numeric|min:0',
            'dc_max'           => 'nullable|numeric|min:0',
            'connectors'       => 'required|string',
        ]);

        $hasVehicles = Vehicle::where('user_id', auth()->id())->exists();

        Vehicle::create([
            'user_id'          => auth()->id(),
            'manufacturer'     => $request->manufacturer,
            'model'            => $request->model,
            'year'             => $request->year ?? 2025,
            'battery_capacity' => $request->battery_capacity,
            'ac_max'           => $request->ac_max ?? 11,
            'dc_max'           => $request->dc_max ?? 100,
            'connectors'       => $request->connectors,
            'is_default'       => !$hasVehicles,
        ]);

        return redirect()->route('user.portal', ['page' => 'vehicles'])->with('success', 'تمت إضافة المركبة بنجاح.');
    }

    public function updateVehicle(Request $request, $id)
    {
        $vehicle = Vehicle::where('user_id', auth()->id())->findOrFail($id);

        $request->validate([
            'manufacturer'     => 'required|string|max:255',
            'model'            => 'required|string|max:255',
            'year'             => 'nullable|integer',
            'battery_capacity' => 'required|numeric|min:1',
            'ac_max'           => 'nullable|numeric|min:0',
            'dc_max'           => 'nullable|numeric|min:0',
            'connectors'       => 'required|string',
        ]);

        $vehicle->update([
            'manufacturer'     => $request->manufacturer,
            'model'            => $request->model,
            'year'             => $request->year ?? $vehicle->year ?? 2025,
            'battery_capacity' => $request->battery_capacity,
            'ac_max'           => $request->ac_max ?? 11,
            'dc_max'           => $request->dc_max ?? 100,
            'connectors'       => $request->connectors,
        ]);

        return redirect()->route('user.portal', ['page' => 'vehicles'])->with('success', 'تم تحديث بيانات المركبة بنجاح.');
    }

    public function destroyVehicle($id)
    {
        $vehicle = Vehicle::where('user_id', auth()->id())->findOrFail($id);
        $vehicle->delete();

        return redirect()->route('user.portal', ['page' => 'vehicles'])->with('success', 'تم حذف المركبة من حسابك.');
    }

    public function setDefaultVehicle($id)
    {
        Vehicle::where('user_id', auth()->id())->update(['is_default' => false]);
        Vehicle::where('user_id', auth()->id())->where('id', $id)->update(['is_default' => true]);

        return redirect()->route('user.portal', ['page' => 'vehicles'])->with('success', 'تم تعيين المركبة كمركبة افتراضية للحجز السريع.');
    }

    public function storeReservation(Request $request)
    {
        $user = auth()->user();

        if ($this->getConsecutiveNoShowCount($user->id) >= 3) {
            return back()->with('error', 'تم إيقاف الحجز لحسابك لتجاوزك 3 حالات غياب أو إلغاء متأخر متتالية. يرجى التواصل مع مدير المحطة لإعادة التفعيل.');
        }

        $request->validate([
            'vehicle_id'  => 'required|exists:vehicles,id',
            'charger_id'  => 'required|exists:chargers,id',
            'current_soc' => 'required|numeric|min:0|max:99',
            'target_soc'  => 'required|numeric|min:1|max:100|gt:current_soc',
            'date'        => 'required|date',
            'start_time'  => 'required',
        ], [
            'target_soc.gt' => 'يرجى إدخال نسبة شحن مستهدفة (Target SOC) أعلى من نسبة البطارية الحالية.',
        ]);

        $vehicle = Vehicle::where('user_id', $user->id)->findOrFail($request->vehicle_id);
        $charger = Charger::with('station')->findOrFail($request->charger_id);

        if ($charger->station && $charger->station->status !== 'Active') {
            return back()->with('error', 'المحطة مغلقة أو تحت الصيانة حالياً ولا يمكن الحجز فيها.');
        }

        if (in_array($charger->status, ['Maintenance', 'OutOfService', 'Out of Service'])) {
            return back()->with('error', 'الشاحن المختار خارج الخدمة أو تحت الصيانة حالياً.');
        }

        $supportedConnectors = array_map('trim', explode(',', $vehicle->connectors));
        $connector = Connector::where('charger_id', $charger->id)
            ->whereIn('connector_type', $supportedConnectors)
            ->first();

        if (!$connector) {
            return back()->with('error', 'مقبس هذا الشاحن غير مدعوم من سيارتك.');
        }

        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        if (!$vehicleMaxPower || $vehicleMaxPower <= 0) {
            return back()->with('error', 'سيارتك لا تدعم قدرة هذا الشاحن.');
        }

        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);
        $socDifference = $request->target_soc - $request->current_soc;
        $requiredEnergy = ($vehicle->battery_capacity * $socDifference) / 100;
        $chargingTimeHours = $requiredEnergy / $actualPower;
        $estimatedDurationMin = (int) ceil($chargingTimeHours * 60);

        $startTime = Carbon::parse($request->date . ' ' . $request->start_time);
        $arrivalDeadline = $startTime->copy()->addMinutes(10);
        $estimatedEndTime = $startTime->copy()->addMinutes($estimatedDurationMin);

        if (in_array($charger->status, ['Busy', 'Charging Completed']) && $startTime->isToday() && $startTime->lte(Carbon::now()->addMinutes(30))) {
            return back()->with('error', 'الشاحن مشغول حالياً بجلسة شحن نشطة.');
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
            return back()->with('error', 'يوجد حجز متداخل على نفس الشاحن في هذا الوقت.');
        }

        $overlappingUser = Reservation::where('user_id', $user->id)
            ->where('date', $request->date)
            ->where('status', 'Confirmed')
            ->where('start_time', '<', $endStr)
            ->where('estimated_end_time', '>', $startStr)
            ->exists();

        if ($overlappingUser) {
            return back()->with('error', 'لديك حجز آخر مؤكد في نفس الفترة الزمنية (BR-002).');
        }

        Reservation::create([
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
            "تم تأكيد حجزك في محطة ({$charger->station->name}) على الشاحن ({$charger->code}) بتاريخ {$request->date} الساعة {$startTime->format('H:i')}. مهلة الوصول حتى {$arrivalDeadline->format('H:i')}.",
            'ReservationConfirmed',
            true
        );

        return redirect()->route('user.portal', ['page' => 'reservations'])->with('success', "تم تأكيد الحجز! الطاقة المطلوبة: " . round($requiredEnergy, 2) . " kWh | المدة التقديرية: {$estimatedDurationMin} دقيقة.");
    }

    public function cancelReservation($id)
    {
        $user = auth()->user();
        $reservation = Reservation::where('user_id', $user->id)->findOrFail($id);

        if ($reservation->status !== 'Confirmed') {
            return back()->with('error', 'لا يمكن إلغاء هذا الحجز.');
        }

        $reservationDateTime = Carbon::parse($reservation->date . ' ' . $reservation->start_time);
        $diffInMinutes = Carbon::now()->diffInMinutes($reservationDateTime, false);

        if ($diffInMinutes < 0) {
            return back()->with('error', 'لا يمكن إلغاء الحجز لأن موعده قد بدأ أو انقضى.');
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

        $newCount = $this->getConsecutiveNoShowCount($user->id);

        FCMService::sendAndSave(
            $user->id,
            '❌ تم إلغاء الحجز',
            "تم إلغاء حجزك رقم #{$reservation->id}. عداد الغياب المتتالي الحالي: ({$newCount}/3).",
            'ReservationCancelled',
            true
        );

        $msg = $reason === 'LateCancellation'
            ? "تم إلغاء الحجز (إلغاء متأخر ضمن آخر ساعة — عداد الغياب الحالي: {$newCount}/3)."
            : 'تم إلغاء الحجز بنجاح بدون عقوبة.';

        return back()->with('success', $msg);
    }

    public function simulateSession($sessionId)
    {
        $this->syncRealTimeSessions();

        $session = ChargingSession::with(['reservation.vehicle', 'reservation.charger'])->findOrFail($sessionId);

        if ($session->charging_status !== 'InProgress') {
            return back()->with('error', 'الجلسة ليست قيد الشحن حالياً.');
        }

        if ($session->current_soc >= $session->target_soc) {
            return back()->with('success', "وصلت البطارية إلى Target SOC ({$session->target_soc}%)! التكلفة الحالية: " . number_format($session->final_cost) . " ل.س.");
        }

        return back()->with('success', 'تم تحديث القراءة حسب الزمن الفعلي المنقضي: نسبة الشحن ' . round($session->current_soc, 1) . '% | الطاقة: ' . $session->energy_delivered_kwh . ' kWh | التكلفة: ' . number_format($session->final_cost) . ' ل.س');
    }

    public function userStopSession($sessionId)
    {
        $this->syncRealTimeSessions();

        $session = ChargingSession::with(['reservation.charger', 'reservation'])->findOrFail($sessionId);

        if ($session->reservation->user_id !== auth()->id()) {
            return back()->with('error', 'غير مصرح لك بإيقاف هذه الجلسة.');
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
            'session_end_reason'    => 'UserStop',
            'grace_period_end_time' => $graceEnd,
            'final_cost'            => $energyCostSyp,
        ]);

        $session->reservation->update(['status' => 'Completed']);
        $charger->update(['status' => 'Charging Completed']);

        FCMService::sendAndSave(
            auth()->id(),
            '🛑 تم إيقاف الشحن بناءً على طلبك (User Stop)',
            "تم إيقاف شحن مركبتك عند نسبة ({$session->current_soc}%) وتكلفة طاقة (" . number_format($energyCostSyp) . " ل.س). بدأت مهلة السماح المجانية (10 دقائق) حتى الساعة {$graceEnd->format('H:i')}، يرجى إخلاء الموقف ليؤكد مدير المحطة المغادرة.",
            'ChargingCompleted',
            true
        );

        return redirect()->route('user.portal', ['page' => 'session'])->with('success', 'تم إيقاف الشحن بناءً على طلبك (User Stop) وبدأت مهلة السماح المجانية (10 دقائق).');
    }

    public function paySession(Request $request, $sessionId)
    {
        $request->validate([
            'payment_method' => 'required|in:Wallet,Cash',
        ], [
            'payment_method.in' => 'يرجى اختيار الدفع عن طريق المحفظة الإلكترونية (Wallet) أو نقداً (Cash).',
        ]);

        $session = ChargingSession::with(['reservation.charger', 'reservation.station'])->findOrFail($sessionId);

        if ($session->reservation->user_id !== auth()->id() && !$this->isManagerOrSuperAdmin()) {
            return back()->with('error', 'غير مصرح لك بسداد هذه الجلسة.');
        }

        if ($session->charging_status !== 'Completed' || is_null($session->vacated_at)) {
            return back()->with('error', 'لا يمكن الدفع قبل إيقاف الشحن وتأكيد مغادرة المركبة من قبل مدير المحطة.');
        }

        $netEnergyCost = max(0, $session->final_cost - $session->overstay_fee_accrued);

        $payment = Payment::firstOrCreate(
            ['session_id' => $session->id],
            [
                'user_id'      => $session->reservation->user_id,
                'energy_cost'  => round($netEnergyCost, 0),
                'overstay_fee' => round($session->overstay_fee_accrued, 0),
                'total_amount' => round($session->final_cost, 0),
                'status'       => 'Pending'
            ]
        );

        if ($payment->status === 'Paid') {
            return back()->with('error', 'تم سداد هذه الجلسة مسبقاً.');
        }

        $payerId = $session->reservation->user_id;
        $methodLabel = $request->payment_method === 'Wallet'
            ? 'المحفظة الإلكترونية (Wallet)'
            : 'الدفع النقدي (كاش لدى مدير المحطة)';

        DB::beginTransaction();
        try {
            if ($request->payment_method === 'Wallet') {
                $wallet = Wallet::firstOrCreate(['user_id' => $payerId], ['balance' => 0]);

                if ($wallet->balance < $payment->total_amount) {
                    DB::rollBack();
                    FCMService::sendAndSave(
                        $payerId,
                        '❌ تعذر إتمام الدفع عبر المحفظة',
                        "رصيد محفظتك الحالي (" . number_format($wallet->balance) . " ل.س) غير كافٍ لسداد الفاتورة البالغة (" . number_format($payment->total_amount) . " ل.س). يرجى شحن المحفظة عند مدير المحطة أو اختيار الدفع نقداً.",
                        'PaymentFailed',
                        false
                    );
                    return back()->with('error', 'تعذر إتمام الدفع: رصيد محفظتك الحالي (' . number_format($wallet->balance) . ' ل.س) أقل من قيمة الفاتورة (' . number_format($payment->total_amount) . ' ل.س). يرجى تعبئة المحفظة أو اختيار الدفع نقداً (كاش).');
                }

                $wallet->balance -= $payment->total_amount;
                $wallet->save();

                WalletTransaction::create([
                    'wallet_id'     => $wallet->id,
                    'type'          => 'Charging Payment',
                    'amount'        => $payment->total_amount,
                    'balance_after' => $wallet->balance,
                    'reference'     => 'سداد فاتورة جلسة شحن #' . $session->id . ' - محطة: ' . ($session->reservation->station->name ?? ''),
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
                "تم سداد مبلغ <b>" . number_format($payment->total_amount) . " ل.س</b> للجلسة رقم #{$session->id} عبر (<b>{$methodLabel}</b>) بنجاح.",
                'PaymentSuccessful',
                true
            );

            return redirect()->route('user.portal', ['page' => 'wallet'])->with('success', "تم سداد الفاتورة (" . number_format($payment->total_amount) . " ل.س) بنجاح عبر {$methodLabel} وتحرير الشاحن!");
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Payment Error: ' . $e->getMessage());
            return back()->with('error', 'حدث خطأ أثناء معالجة الدفع: ' . $e->getMessage());
        }
    }

    public function depositWallet(Request $request)
    {
        $request->validate([
            'amount'         => 'required|numeric|min:1000',
            'deposit_method' => 'nullable|in:ShamCash,Office,Card',
            'reference_code' => 'nullable|string|max:100',
        ], [
            'amount.min' => 'الحد الأدنى لشحن المحفظة هو 1,000 ل.س.',
        ]);

        $method = $request->input('deposit_method', 'Office');
        $methodNames = [
            'ShamCash' => 'شام كاش (Sham Cash)',
            'Office'   => 'مكتب دفع معتمد (كاش)',
            'Card'     => 'بطاقة ائتمان / بنكية',
        ];
        $methodLabel = $methodNames[$method] ?? 'شحن رصيد';
        $ref = $request->filled('reference_code') ? " - مرجع: {$request->reference_code}" : '';

        $wallet = Wallet::firstOrCreate(['user_id' => auth()->id()], ['balance' => 0]);
        $wallet->balance += $request->amount;
        $wallet->save();

        WalletTransaction::create([
            'wallet_id'     => $wallet->id,
            'type'          => 'Deposit',
            'amount'        => $request->amount,
            'balance_after' => $wallet->balance,
            'reference'     => $methodLabel . $ref,
        ]);

        FCMService::sendAndSave(
            auth()->id(),
            '💰 تم شحن محفظتك الإلكترونية',
            "تم إيداع <b>" . number_format($request->amount) . " ل.س</b> في محفظتك عبر ({$methodLabel}). رصيدك الحالي: <b>" . number_format($wallet->balance) . " ل.س</b>.",
            'General',
            true
        );

        return back()->with('success', 'تم شحن المحفظة بمبلغ ' . number_format($request->amount) . ' ل.س بنجاح.');
    }

    public function updateProfile(Request $request)
    {
        $user = auth()->user();

        $request->validate([
            'full_name' => 'required|string|max:255',
            'phone'     => 'nullable|string|max:30|unique:users,phone,' . $user->id,
            'email'     => 'required|email|max:255|unique:users,email,' . $user->id,
            'password'  => 'nullable|string|min:6|confirmed',
        ], [
            'full_name.required' => 'الاسم الكامل مطلوب.',
            'email.unique'       => 'البريد الإلكتروني مستخدم من قبل حساب آخر.',
            'phone.unique'       => 'رقم الهاتف مستخدم من قبل حساب آخر.',
            'password.min'       => 'كلمة المرور الجديدة يجب ألا تقل عن 6 محارف.',
            'password.confirmed' => 'تأكيد كلمة المرور غير متطابق.',
        ]);

        $data = [
            'full_name' => $request->full_name,
            'phone'     => $request->phone,
            'email'     => strtolower(trim($request->email)),
        ];

        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $user->update($data);

        return redirect()->route('user.portal', ['page' => 'profile'])->with('success', 'تم تحديث بياناتك الشخصية بنجاح.');
    }

    public function deleteAccount(Request $request)
    {
        $user = auth()->user();

        $hasUnpaidOrActive = ChargingSession::whereHas('reservation', fn ($q) => $q->where('user_id', $user->id))
            ->where('charging_status', 'InProgress')
            ->exists();

        if ($hasUnpaidOrActive) {
            return back()->with('error', 'لا يمكن حذف الحساب أثناء وجود جلسة شحن جارية.');
        }

        $confirmedChargerIds = Reservation::where('user_id', $user->id)
            ->where('status', 'Confirmed')
            ->pluck('charger_id')
            ->unique();

        Reservation::where('user_id', $user->id)
            ->where('status', 'Confirmed')
            ->update(['status' => 'Cancelled', 'cancelled_by' => 'User', 'cancelled_at' => now()]);

        foreach ($confirmedChargerIds as $chargerId) {
            $this->releaseChargerIfNoOtherBookings((int) $chargerId);
        }

        $user->update(['status' => 'deleted']);
        auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', 'تم إغلاق وحذف حسابك بنجاح.');
    }

    public function toggleFavoriteStation($stationId)
    {
        $exists = DB::table('favorites')
            ->where('user_id', auth()->id())
            ->where('station_id', $stationId)
            ->exists();

        if ($exists) {
            DB::table('favorites')
                ->where('user_id', auth()->id())
                ->where('station_id', $stationId)
                ->delete();
            return back()->with('success', 'تمت إزالة المحطة من قائمة المفضلة.');
        }

        DB::table('favorites')->insert([
            'user_id'    => auth()->id(),
            'station_id' => $stationId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('success', 'تمت إضافة المحطة إلى قائمة المفضلة ❤️');
    }

    public function storeReview(Request $request)
    {
        $request->validate([
            'station_id' => 'required|exists:stations,id',
            'rating'     => 'required|integer|min:1|max:5',
            'comment'    => 'nullable|string|max:500',
        ]);

        $hasVisitedStation = DB::table('reservations')
            ->leftJoin('charging_sessions', 'reservations.id', '=', 'charging_sessions.reservation_id')
            ->where('reservations.user_id', auth()->id())
            ->where('reservations.station_id', $request->station_id)
            ->where(function ($q) {
                $q->where('reservations.status', 'Completed')
                  ->orWhere('charging_sessions.charging_status', 'Completed');
            })
            ->exists();

        if (!$hasVisitedStation) {
            return back()->with('error', 'عذراً، لا يمكنك تقييم هذه المحطة لأنك لم تقم بزيارتها وإتمام جلسة شحن فيها بعد.');
        }

        Review::updateOrCreate(
            ['user_id' => auth()->id(), 'station_id' => $request->station_id],
            ['rating' => $request->rating, 'comment' => $request->comment]
        );

        return redirect()->route('user.portal', ['page' => 'reviews'])->with('success', 'تم حفظ تقييمك للمحطة التي زرتها بنجاح.');
    }

    public function storeTicket(Request $request)
    {
        $request->validate([
            'category'   => 'nullable|string|max:100',
            'subject'    => 'nullable|string|max:255',
            'message'    => 'required|string|max:1000',
            'station_id' => 'nullable|exists:stations,id',
            'session_id' => 'nullable|exists:charging_sessions,id',
        ]);

        Report::create([
            'user_id'    => auth()->id(),
            'station_id' => $request->station_id,
            'session_id' => $request->session_id,
            'category'   => $request->input('category', 'Other'),
            'subject'    => $request->subject,
            'message'    => $request->message,
            'status'     => 'Open',
        ]);

        return redirect()->route('user.portal', ['page' => 'support'])->with('success', 'تم إرسال تذكرة الدعم للإدارة بنجاح.');
    }
}
