<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Station;
use App\Models\Charger;
use App\Models\Connector;
use App\Models\Reservation;
use App\Models\ChargingSession;
use App\Models\User;
use App\Models\Payment;
use App\Models\Report;
use App\Services\FCMService;
use Carbon\Carbon;

class StationManagerController extends Controller
{
    /**
     * 1. عرض لوحة تحكم مدير المحطة (Station Manager Dashboard)
     */
    public function index()
    {
        $stations = Station::with('chargers')->get();

        $reservations = Reservation::with(['user', 'vehicle', 'station', 'charger'])
            ->orderBy('date', 'desc')
            ->orderBy('start_time', 'desc')
            ->get();

        // الجلسات التي وصلت إلى Target SOC وتنتظر ضغطة إيقاف من المدير
        $needingStopSessions = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.charger'])
            ->where('charging_status', 'InProgress')
            ->whereColumn('current_soc', '>=', 'target_soc')
            ->get();

        // جميع الجلسات الجارية أو المكتملة التي لم تغادر بعد
        $activeSessions = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.charger'])
            ->whereIn('charging_status', ['InProgress', 'Completed'])
            ->whereNull('vacated_at')
            ->latest()
            ->get();

        // المستخدمون المحظورون بسبب 3 حالات غياب متتالية
        $blockedUsers = User::where('no_show_count', '>=', 3)->get();

        return view('manager.dashboard', compact(
            'stations',
            'reservations',
            'needingStopSessions',
            'activeSessions',
            'blockedUsers'
        ));
    }

    /**
     * تأكيد وصول المستخدم وبدء جلسة الشحن + تصفير عداد الغياب
     */
    public function startCharging($reservationId)
    {
        $reservation = Reservation::with(['vehicle', 'charger', 'user'])->findOrFail($reservationId);

        if ($reservation->status !== 'Confirmed') {
            return back()->with('error', 'لا يمكن بدء الشحن، الحجز ليس في حالة Confirmed.');
        }

        $charger = $reservation->charger;
        $vehicle = $reservation->vehicle;
        $vehicleMaxPower = $charger->type === 'AC' ? $vehicle->ac_max : $vehicle->dc_max;
        $actualPower = min($charger->max_power_kw, $vehicleMaxPower);

        ChargingSession::create([
            'reservation_id'       => $reservation->id,
            'actual_start_time'    => Carbon::now(),
            'current_soc'          => $reservation->current_soc_at_booking,
            'target_soc'           => $reservation->target_soc,
            'energy_delivered_kwh' => 0,
            'actual_power_kw'      => $actualPower,
            'charging_status'      => 'InProgress',
        ]);

        $charger->update(['status' => 'Busy']);

        // تصفير عداد الغياب عند بدء جلسة ناجحة
        if ($reservation->user && $reservation->user->no_show_count > 0) {
            $reservation->user->update(['no_show_count' => 0]);
        }

        FCMService::sendAndSave($reservation->user_id, 'بدء الشحن', 'بدأت جلسة الشحن الخاصة بمركبتك.', 'ChargingStarted');

        return back()->with('success', 'تم تأكيد وصول العميل وبدء جلسة الشحن بنجاح!');
    }

    /**
     * تسجيل عدم الحضور (NoShow) أو التأخر أكثر من 10 دقائق (LateArrival)
     */
    public function markNoShow(Request $request, $reservationId)
    {
        $reservation = Reservation::with('user')->findOrFail($reservationId);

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
                'status'       => 'NoShow',
                'cancelled_by' => 'Manager',
                'cancelled_at' => Carbon::now(),
            ]);
        }

        if ($reservation->user) {
            $reservation->user->increment('no_show_count');
        }

        Charger::where('id', $reservation->charger_id)->update(['status' => 'Available']);

        return back()->with('success', "تم تحويل الحجز إلى ({$type}) وزيادة عداد الغياب للمستخدم وتحرير الشاحن.");
    }

    /**
     * إيقاف الشحن يدوياً من قبل المدير وبدء فترة السماح (10 دقائق)
     */
    public function stopCharging(Request $request, $sessionId)
    {
        $session = ChargingSession::with(['reservation.charger', 'reservation'])->findOrFail($sessionId);

        if ($session->charging_status !== 'InProgress') {
            return back()->with('error', 'الجلسة منتهية بالفعل.');
        }

        $now = Carbon::now();
        $charger = $session->reservation->charger;
        $pricePerKwh = $charger->type === 'AC' ? 0.25 : 0.40;
        $energyCost = $session->energy_delivered_kwh * $pricePerKwh;

        $session->update([
            'charging_status'       => 'Completed',
            'actual_end_time'       => $now,
            'session_end_reason'    => $request->input('reason', 'TargetReached'),
            'grace_period_end_time' => $now->copy()->addMinutes(10),
            'final_cost'            => round($energyCost, 2),
        ]);

        $session->reservation->update(['status' => 'Completed']);
        $charger->update(['status' => 'Charging Completed']);

        FCMService::sendAndSave(
            $session->reservation->user_id,
            'انتهاء الشحن وبدء فترة السماح',
            'اكتمل الشحن. لديك 10 دقائق فترة سماح مجانية لإخلاء الموقف قبل احتساب رسوم التأخير.',
            'ChargingCompleted'
        );

        return back()->with('success', 'تم إيقاف الشحن بنجاح، وحالة الشاحن الآن (Charging Completed). بدأت مهلة السماح (10 دقائق).');
    }

    /**
     * تأكيد مغادرة السيارة وحساب رسوم التأخير (Overstay Fees)
     */
    public function confirmDeparture($sessionId)
    {
        $session = ChargingSession::with('reservation.charger')->findOrFail($sessionId);

        if ($session->charging_status !== 'Completed') {
            return back()->with('error', 'يجب إيقاف الشحن أولاً قبل تأكيد المغادرة.');
        }

        $now = Carbon::now();
        $gracePeriodEnd = Carbon::parse($session->grace_period_end_time);
        $overstayFee = 0;
        $overstayMinutes = 0;

        if ($now->greaterThan($gracePeriodEnd)) {
            $overstayMinutes = $gracePeriodEnd->diffInMinutes($now);
            $feePeriods = ceil($overstayMinutes / 5);
            $overstayFee = $feePeriods * 5000; // 5000 ل.س لكل 5 دقائق تأخير
        }

        $finalCost = $session->final_cost + $overstayFee;

        $session->update([
            'vacated_at'           => $now,
            'overstay_fee_accrued' => $overstayFee,
            'final_cost'           => round($finalCost, 2),
        ]);

        return back()->with('success', "تم تأكيد مغادرة السيارة! دقائق التأخير بعد السماح: {$overstayMinutes} دقيقة | غرامة التأخير: {$overstayFee} | التكلفة النهائية المطلوبة للدفع: {$finalCost}");
    }

    /**
     * تغيير حالة الشاحن (Available / OutOfService / Maintenance)
     */
    public function updateChargerStatus(Request $request, $chargerId)
    {
        $request->validate(['status' => 'required|in:Available,OutOfService,Maintenance']);
        $charger = Charger::findOrFail($chargerId);
        $charger->update(['status' => $request->status]);

        return back()->with('success', "تم تحديث حالة الشاحن {$charger->code} إلى {$request->status}.");
    }

    /**
     * إعادة تفعيل مستخدم محظور (تصفير عداد الغياب no_show_count)
     */
    public function resetUserNoShow($userId)
    {
        $user = User::findOrFail($userId);
        $user->update(['no_show_count' => 0]);

        return back()->with('success', "تمت إعادة تفعيل الحجز للمستخدم ({$user->full_name}) وتصفير عداد الغياب.");
    }

    /**
     * 2. لوحة تحكم المشرف العام (Super Admin Dashboard)
     */
    public function adminDashboard()
    {
        $stats = [
            'users_count'        => User::count(),
            'stations_count'     => Station::count(),
            'chargers_count'     => Charger::count(),
            'reservations_count' => Reservation::count(),
            'active_sessions'    => ChargingSession::where('charging_status', 'InProgress')->count(),
            'total_energy'       => round(ChargingSession::sum('energy_delivered_kwh'), 2),
            'total_revenue'      => round(Payment::where('status', 'Paid')->sum('total_amount'), 2),
        ];

        $stations = Station::with('chargers')->orderBy('created_at', 'desc')->get();
        $reports = Report::with('user')->orderBy('created_at', 'desc')->get();

        return view('admin.dashboard', compact('stats', 'stations', 'reports'));
    }

    /**
     * إضافة شاحن ومقبس جديد للمحطة من لوحة المشرف العام
     */
    public function storeCharger(Request $request)
    {
        $request->validate([
            'station_id'     => 'required|exists:stations,id',
            'code'           => 'required|string|max:100',
            'type'           => 'required|in:AC,DC',
            'max_power_kw'   => 'required|numeric|min:1',
            'connector_type' => 'required|in:Type 2,CCS2,CHAdeMO',
        ]);

        $charger = Charger::create([
            'station_id'   => $request->station_id,
            'code'         => $request->code,
            'type'         => $request->type,
            'max_power_kw' => $request->max_power_kw,
            'status'       => 'Available',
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

    /**
     * الرد على تذاكر الدعم الفني
     */
    public function replyReport(Request $request, $id)
    {
        $request->validate(['admin_reply' => 'required|string']);
        $report = Report::findOrFail($id);
        $report->update([
            'admin_reply' => $request->admin_reply,
            'status'      => 'replied',
        ]);

        FCMService::sendAndSave($report->user_id, 'تحديث تذكرة الدعم', 'تم الرد على تذكرة الدعم الخاصة بك.', 'TicketUpdated');

        return back()->with('success', 'تم إرسال الرد للمستخدم بنجاح.');
    }
}
