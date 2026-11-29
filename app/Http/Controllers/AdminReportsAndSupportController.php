<?php

namespace App\Http\Controllers;

use App\Models\Charger;
use App\Models\ChargingSession;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Report;
use App\Models\Reservation;
use App\Models\Review;
use App\Models\Station;
use App\Models\User;
use App\Models\Wallet;
use App\Services\FCMService;
use App\Traits\PortalHelpers;
use Illuminate\Http\Request;

class AdminReportsAndSupportController extends Controller
{
    use PortalHelpers;

    public function ticketsPage()
    {
        if (!$this->isSupportOrSuperAdmin()) {
            return redirect()->route('dashboard')->with('error', 'قسم الشكاوى والدعم مخصص للمشرف العام وموظفي الدعم فقط.');
        }

        $reports = Report::with(['user', 'assignee', 'station'])
            ->orderBy('created_at', 'desc')
            ->get();

        return view('tickets', compact('reports'));
    }

    public function replyReport(Request $request, $id)
    {
        if (!$this->isSupportOrSuperAdmin()) {
            return redirect()->route('dashboard')->with('error', 'الرد على الشكاوى مخصص للمشرف العام وموظفي الدعم الفني فقط.');
        }

        $request->validate(['admin_reply' => 'required|string']);
        $report = Report::findOrFail($id);
        $report->update([
            'admin_reply' => $request->admin_reply,
            'status'      => 'Resolved',
        ]);

        FCMService::sendAndSave(
            $report->user_id,
            '💬 رد الإدارة على تذكرة الدعم الخاصة بك',
            "رد الإدارة: {$request->admin_reply}",
            'TicketUpdated',
            true
        );

        return back()->with('success', 'تم إرسال الرد للمستخدم بنجاح.');
    }

    public function notificationsPage()
    {
        if (!$this->isSuperAdminUser()) {
            return redirect()->route('dashboard')->with('error', 'مركز الإشعارات العام مخصص للمشرف العام فقط.');
        }
        $notifications = Notification::with('user')->orderBy('created_at', 'desc')->get();
        $users = User::all();
        $stations = Station::all();
        return view('notifications', compact('notifications', 'users', 'stations'));
    }

    public function sendNotification(Request $request)
    {
        if (!$this->isSuperAdminUser()) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بإرسال إشعارات عامة.');
        }

        $request->validate([
            'user_id' => 'required|exists:users,id',
            'title'   => 'required|string|max:255',
            'body'    => 'required|string',
        ]);

        FCMService::sendAndSave(
            (int) $request->user_id,
            $request->title,
            $request->body,
            'AdminAlert',
            true
        );

        return redirect()->route('notifications.page')->with('success', 'تم إرسال الإشعار إلى الويب والهاتف والبريد الإلكتروني للمستخدم بنجاح.');
    }

    public function sendEmergencyBroadcast(Request $request)
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return back()->with('error', 'غير مصرح لك بإرسال تنبيهات الطوارئ.');
        }

        $request->validate([
            'station_id' => 'nullable|exists:stations,id',
            'title'      => 'required|string|max:255',
            'body'       => 'required|string',
        ]);

        $targetStationId = $this->isSuperAdminUser() ? $request->station_id : $this->getManagerStationId();

        if (!empty($targetStationId) && $targetStationId > 0) {
            $userIds = Reservation::where('station_id', $targetStationId)
                ->whereIn('status', ['Confirmed', 'Completed'])
                ->pluck('user_id')
                ->unique();
        } else {
            $userIds = User::pluck('id');
        }

        foreach ($userIds as $uid) {
            FCMService::sendAndSave(
                (int) $uid,
                '🚨 تنبيه طارئ: ' . $request->title,
                $request->body,
                'Emergency',
                true
            );
        }

        return back()->with('success', 'تم بث الإنذار الطارئ إلى جميع المستخدمين المستهدفين (' . $userIds->count() . ').');
    }

    public function markAllNotificationsRead()
    {
        Notification::where('user_id', auth()->id())->update([
            'is_read' => true,
            'read_at' => now(),
        ]);
        return back()->with('success', 'تم تحديد جميع الإشعارات كمقروءة.');
    }

    public function reportsPage(Request $request)
    {
        $this->syncRealTimeSessions();

        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بالدخول إلى صفحة التقارير.');
        }

        $managerStationId = $this->getManagerStationId();
        $selectedStationId = ($managerStationId !== null && $managerStationId > 0)
            ? $managerStationId
            : ($request->filled('station_id') ? (int) $request->station_id : null);

        $fromDate = $request->input('from_date');
        $toDate   = $request->input('to_date');
        $sortBy   = $request->input('sort_by', 'latest');
        $pricing  = $this->getPricingSettings();

        $stationsList = ($managerStationId !== null && $managerStationId > 0)
            ? Station::where('id', $managerStationId)->get()
            : Station::orderBy('name')->get();

        $sessionsQuery = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.station', 'reservation.charger', 'payment']);

        if ($selectedStationId) {
            $sessionsQuery->whereHas('reservation', fn ($q) => $q->where('station_id', $selectedStationId));
        }
        if ($fromDate) {
            $sessionsQuery->whereDate('created_at', '>=', $fromDate);
        }
        if ($toDate) {
            $sessionsQuery->whereDate('created_at', '<=', $toDate);
        }

        if ($sortBy === 'highest_cost') {
            $sessionsQuery->orderBy('final_cost', 'desc');
        } elseif ($sortBy === 'highest_energy') {
            $sessionsQuery->orderBy('energy_delivered_kwh', 'desc');
        } elseif ($sortBy === 'oldest') {
            $sessionsQuery->orderBy('id', 'asc');
        } else {
            $sessionsQuery->orderBy('id', 'desc');
        }
        $sessionsReport = $sessionsQuery->get();

        $reservationsQuery = Reservation::with(['user', 'vehicle', 'station', 'charger']);
        if ($selectedStationId) {
            $reservationsQuery->where('station_id', $selectedStationId);
        }
        if ($fromDate) {
            $reservationsQuery->whereDate('date', '>=', $fromDate);
        }
        if ($toDate) {
            $reservationsQuery->whereDate('date', '<=', $toDate);
        }
        $reservationsReport = $reservationsQuery->orderBy('date', 'desc')->get();

        $paymentsQuery = Payment::with(['user', 'session.reservation.station', 'session.reservation.charger']);
        if ($selectedStationId) {
            $paymentsQuery->whereHas('session.reservation', fn ($q) => $q->where('station_id', $selectedStationId));
        }
        if ($fromDate) {
            $paymentsQuery->whereDate('created_at', '>=', $fromDate);
        }
        if ($toDate) {
            $paymentsQuery->whereDate('created_at', '<=', $toDate);
        }
        $paymentsReport = $paymentsQuery->orderBy('id', 'desc')->get();

        $popularStationsReport = $stationsList->map(function ($st) use ($fromDate, $toDate) {
            $resQ = Reservation::where('station_id', $st->id);
            if ($fromDate) $resQ->whereDate('date', '>=', $fromDate);
            if ($toDate)   $resQ->whereDate('date', '<=', $toDate);
            $resIds = $resQ->pluck('id');

            $sessions = ChargingSession::whereIn('reservation_id', $resIds)->get();
            $sessionIds = $sessions->pluck('id');

            $revenue = Payment::whereIn('session_id', $sessionIds)->where('status', 'Paid')->sum('total_amount');
            $energy  = $sessions->sum('energy_delivered_kwh');
            $avgRating = Review::where('station_id', $st->id)->avg('rating');

            $st->report_reservations_count = $resIds->count();
            $st->report_sessions_count     = $sessions->count();
            $st->report_total_energy       = round($energy, 2);
            $st->report_total_revenue      = round($revenue, 0);
            $st->report_avg_rating         = $avgRating ? round($avgRating, 1) : 0;
            $st->active_chargers_count     = Charger::where('station_id', $st->id)->where('status', 'Available')->count();
            $st->total_chargers_count      = Charger::where('station_id', $st->id)->count();

            return $st;
        })->sortByDesc('report_sessions_count')->values();

        $usersReport = User::orderBy('id', 'desc')->get()->map(function ($u) {
            $u->no_show_count  = $this->getConsecutiveNoShowCount($u->id);
            $u->wallet_balance = Wallet::where('user_id', $u->id)->value('balance') ?? 0;
            $u->total_sessions = ChargingSession::whereHas('reservation', fn ($q) => $q->where('user_id', $u->id))->count();
            $u->total_paid     = Payment::where('user_id', $u->id)->where('status', 'Paid')->sum('total_amount');
            return $u;
        });

        $summary = [
            'total_users'         => User::count(),
            'active_users'        => User::where('status', 'active')->count(),
            'total_stations'      => $stationsList->count(),
            'active_chargers'     => Charger::when($selectedStationId, fn ($q) => $q->where('station_id', $selectedStationId))
                                        ->where('status', 'Available')->count(),
            'reservations_count'  => $reservationsReport->count(),
            'sessions_count'      => $sessionsReport->count(),
            'total_energy_kwh'    => round($sessionsReport->sum('energy_delivered_kwh'), 2),
            'paid_revenue_syp'    => round($paymentsReport->where('status', 'Paid')->sum('total_amount'), 0),
            'pending_revenue_syp' => round($paymentsReport->where('status', 'Pending')->sum('total_amount'), 0),
            'wallet_revenue_syp'  => round($paymentsReport->where('status', 'Paid')->where('payment_method', 'Wallet')->sum('total_amount'), 0),
            'cash_revenue_syp'    => round($paymentsReport->where('status', 'Paid')->where('payment_method', 'Cash')->sum('total_amount'), 0),
        ];

        return view('reports', compact(
            'stationsList',
            'selectedStationId',
            'fromDate',
            'toDate',
            'sortBy',
            'pricing',
            'summary',
            'popularStationsReport',
            'sessionsReport',
            'reservationsReport',
            'paymentsReport',
            'usersReport'
        ));
    }
}
