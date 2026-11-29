<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Charger;
use App\Models\ChargingSession;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Report;
use App\Models\Reservation;
use App\Models\Review;
use App\Models\Station;
use App\Models\User;
use App\Services\FCMService;
use App\Traits\ApiPortalHelpers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupportAndReportingApiController extends Controller
{
    use ApiPortalHelpers;

    // =========================================================================
    // 1. المفضلة، التقييمات (BR-012)، تذاكر المستخدم، والإشعارات
    // =========================================================================

    public function favorites(Request $request)
    {
        $favIds = DB::table('favorites')->where('user_id', $request->user()->id)->pluck('station_id');
        $stations = Station::with('chargers')->whereIn('id', $favIds)->get();
        return $this->successResponse('تم جلب المحطات المفضلة بنجاح.', $stations);
    }

    public function toggleFavorite(Request $request, $stationId)
    {
        $userId = $request->user()->id;
        $exists = DB::table('favorites')->where('user_id', $userId)->where('station_id', $stationId)->exists();

        if ($exists) {
            DB::table('favorites')->where('user_id', $userId)->where('station_id', $stationId)->delete();
            return $this->successResponse('تمت إزالة المحطة من المفضلة.', ['is_favorite' => false]);
        }

        DB::table('favorites')->insert([
            'user_id'    => $userId,
            'station_id' => $stationId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->successResponse('تمت إضافة المحطة إلى المفضلة.', ['is_favorite' => true]);
    }

    public function stationReviews($stationId)
    {
        $reviews = Review::with('user:id,full_name')->where('station_id', $stationId)->latest()->get();
        return $this->successResponse('تم جلب تقييمات المحطة.', $reviews);
    }

    public function storeReview(Request $request)
    {
        $request->validate([
            'station_id' => 'required|exists:stations,id',
            'rating'     => 'required|integer|min:1|max:5',
            'comment'    => 'nullable|string|max:500',
        ]);

        $hasVisited = DB::table('reservations')
            ->leftJoin('charging_sessions', 'reservations.id', '=', 'charging_sessions.reservation_id')
            ->where('reservations.user_id', $request->user()->id)
            ->where('reservations.station_id', $request->station_id)
            ->where(function ($q) {
                $q->where('reservations.status', 'Completed')
                  ->orWhere('charging_sessions.charging_status', 'Completed');
            })
            ->exists();

        if (!$hasVisited) {
            return $this->errorResponse('عذراً، لا يمكنك تقييم هذه المحطة قبل إتمام جلسة شحن مكتملة فيها (BR-012).', 403);
        }

        $review = Review::updateOrCreate(
            ['user_id' => $request->user()->id, 'station_id' => $request->station_id],
            ['rating' => $request->rating, 'comment' => $request->comment]
        );

        return $this->successResponse('تم حفظ التقييم بنجاح.', $review, 201);
    }

    public function myTickets(Request $request)
    {
        $tickets = Report::with(['station:id,name', 'assignee:id,full_name'])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get();

        return $this->successResponse('تم جلب تذاكر الدعم الخاصة بك.', $tickets);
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

        $ticket = Report::create([
            'user_id'    => $request->user()->id,
            'station_id' => $request->station_id,
            'session_id' => $request->session_id,
            'category'   => $request->input('category', 'Other'),
            'subject'    => $request->subject,
            'message'    => $request->message,
            'status'     => 'Open',
        ]);

        return $this->successResponse('تم إرسال تذكرة الدعم بنجاح.', $ticket, 201);
    }

    public function notifications(Request $request)
    {
        $list = Notification::where('user_id', $request->user()->id)->latest()->get();
        return $this->successResponse('تم جلب الإشعارات بنجاح.', $list);
    }

    public function markNotificationRead(Request $request, $id)
    {
        Notification::where('user_id', $request->user()->id)->where('id', $id)->update([
            'is_read' => true,
            'read_at' => now(),
        ]);

        return $this->successResponse('تم تحديد الإشعار كمقروء.');
    }

    public function markAllNotificationsRead(Request $request)
    {
        Notification::where('user_id', $request->user()->id)->update([
            'is_read' => true,
            'read_at' => now(),
        ]);

        return $this->successResponse('تم تحديد جميع الإشعارات كمقروءة.');
    }

    // =========================================================================
    // 2. الإحصائيات، التقارير، إدارة التذاكر، والبث الطارئ (Admin / Support)
    // =========================================================================

    public function dashboardStats(Request $request)
    {
        $this->syncRealTimeSessions();

        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'reports.view')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $managerStationId = $this->getManagerStationId($user);
        $pricing = $this->getPricingSettings();

        if ($managerStationId !== null) {
            $stats = [
                'users_count'        => User::count(),
                'stations_count'     => $managerStationId > 0 ? 1 : 0,
                'chargers_count'     => Charger::where('station_id', $managerStationId)->count(),
                'reservations_count' => Reservation::where('station_id', $managerStationId)->count(),
                'active_sessions'    => ChargingSession::where('charging_status', 'InProgress')
                                            ->whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId))->count(),
                'total_energy_kwh'   => round(ChargingSession::whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId))->sum('energy_delivered_kwh'), 2),
                'total_revenue_syp'  => round(Payment::where('status', 'Paid')
                                            ->whereHas('session.reservation', fn ($q) => $q->where('station_id', $managerStationId))->sum('total_amount'), 0),
                'pricing'            => $pricing,
            ];
        } else {
            $stats = [
                'users_count'        => User::count(),
                'stations_count'     => Station::count(),
                'chargers_count'     => Charger::count(),
                'reservations_count' => Reservation::count(),
                'active_sessions'    => ChargingSession::where('charging_status', 'InProgress')->count(),
                'total_energy_kwh'   => round(ChargingSession::sum('energy_delivered_kwh'), 2),
                'total_revenue_syp'  => round(Payment::where('status', 'Paid')->sum('total_amount'), 0),
                'pricing'            => $pricing,
            ];
        }

        return $this->successResponse('تم جلب إحصائيات لوحة التحكم محدثة حسب الزمن الفعلي بنجاح.', $stats);
    }

    public function allTickets(Request $request)
    {
        if (!$this->canAccessSupportTickets($request->user())) {
            return $this->errorResponse('قسم الشكاوى مخصص للمشرف العام وموظفي الدعم الفني فقط.', 403);
        }

        return $this->successResponse(
            'تم جلب جميع تذاكر الدعم.',
            Report::with(['user', 'assignee', 'station'])->latest()->get()
        );
    }

    public function replyTicket(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'tickets.update') && !$this->canAccessSupportTickets($request->user())) {
            return $this->errorResponse('الرد على الشكاوى مخصص للمشرف العام وموظفي الدعم الفني فقط.', 403);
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

        return $this->successResponse('تم إرسال الرد للمستخدم بنجاح.', $report);
    }

    public function sendEmergencyBroadcast(Request $request)
    {
        $user = $request->user();
        if (!$this->isManagerOrAdmin($user)) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $request->validate([
            'station_id' => 'nullable|exists:stations,id',
            'title'      => 'required|string|max:255',
            'body'       => 'required|string',
        ]);

        $targetStationId = $this->isSuperAdmin($user) ? $request->station_id : $this->getManagerStationId($user);

        if (!empty($targetStationId) && $targetStationId > 0) {
            $userIds = Reservation::where('station_id', $targetStationId)
                ->whereIn('status', ['Confirmed', 'Completed'])
                ->pluck('user_id')
                ->unique();
        } else {
            $userIds = User::pluck('id');
        }

        foreach ($userIds as $uid) {
            FCMService::sendAndSave((int) $uid, '🚨 تنبيه طارئ: ' . $request->title, $request->body, 'Emergency', true);
        }

        return $this->successResponse('تم بث الإنذار الطارئ بنجاح.', ['recipients_count' => $userIds->count()]);
    }

    public function reports(Request $request)
    {
        $this->syncRealTimeSessions();

        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'reports.view')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $managerStationId = $this->getManagerStationId($user);
        $stationId = ($managerStationId !== null) ? $managerStationId : $request->input('station_id');
        $fromDate  = $request->input('from_date');
        $toDate    = $request->input('to_date');

        $sessionsQ = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.station', 'reservation.charger', 'payment']);
        if ($stationId) $sessionsQ->whereHas('reservation', fn ($q) => $q->where('station_id', $stationId));
        if ($fromDate)  $sessionsQ->whereDate('created_at', '>=', $fromDate);
        if ($toDate)    $sessionsQ->whereDate('created_at', '<=', $toDate);
        $sessions = $sessionsQ->orderBy('id', 'desc')->get();

        $paymentsQ = Payment::with('user');
        if ($stationId) $paymentsQ->whereHas('session.reservation', fn ($q) => $q->where('station_id', $stationId));
        if ($fromDate)  $paymentsQ->whereDate('created_at', '>=', $fromDate);
        if ($toDate)    $paymentsQ->whereDate('created_at', '<=', $toDate);
        $payments = $paymentsQ->orderBy('id', 'desc')->get();

        return $this->successResponse('تم جلب التقارير الإدارية بنجاح.', [
            'summary' => [
                'total_users'      => User::count(),
                'total_stations'   => $stationId ? 1 : Station::count(),
                'sessions_count'   => $sessions->count(),
                'total_energy_kwh' => round($sessions->sum('energy_delivered_kwh'), 2),
                'paid_revenue_syp' => round($payments->where('status', 'Paid')->sum('total_amount'), 0),
            ],
            'sessions_report' => $sessions,
            'payments_report' => $payments,
        ]);
    }
}
