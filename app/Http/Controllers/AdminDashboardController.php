<?php

namespace App\Http\Controllers;

use App\Models\Charger;
use App\Models\ChargingSession;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Wallet;
use App\Traits\PortalHelpers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AdminDashboardController extends Controller
{
    use PortalHelpers;

    public function dashboardPage()
    {
        $this->syncRealTimeSessions();

        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal');
        }

        $managerStationId = $this->getManagerStationId();
        $pricing = $this->getPricingSettings();

        if ($managerStationId !== null && $managerStationId > 0) {
            $stats = [
                'users_count'        => User::count(),
                'stations_count'     => 1,
                'chargers_count'     => Charger::where('station_id', $managerStationId)->count(),
                'reservations_count' => Reservation::where('station_id', $managerStationId)->count(),
                'active_sessions'    => ChargingSession::where('charging_status', 'InProgress')
                                            ->whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId))->count(),
                'total_energy'       => round(ChargingSession::whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId))->sum('energy_delivered_kwh'), 2),
                'total_revenue'      => round(Payment::where('status', 'Paid')
                                            ->whereHas('session.reservation', fn ($q) => $q->where('station_id', $managerStationId))->sum('total_amount'), 0),
            ];

            $needingStopSessions = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.charger'])
                ->where('charging_status', 'InProgress')
                ->whereColumn('current_soc', '>=', 'target_soc')
                ->whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId))
                ->get();

            $recentReservations = Reservation::with(['user', 'station', 'charger'])
                ->where('station_id', $managerStationId)
                ->latest()
                ->take(6)
                ->get();
        } else {
            $stats = [
                'users_count'        => User::count(),
                'stations_count'     => Station::count(),
                'chargers_count'     => Charger::count(),
                'reservations_count' => Reservation::count(),
                'active_sessions'    => ChargingSession::where('charging_status', 'InProgress')->count(),
                'total_energy'       => round(ChargingSession::sum('energy_delivered_kwh'), 2),
                'total_revenue'      => round(Payment::where('status', 'Paid')->sum('total_amount'), 0),
            ];

            $needingStopSessions = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.charger'])
                ->where('charging_status', 'InProgress')
                ->whereColumn('current_soc', '>=', 'target_soc')
                ->get();

            $recentReservations = Reservation::with(['user', 'station', 'charger'])
                ->latest()
                ->take(6)
                ->get();
        }

        return view('dashboard', compact('stats', 'needingStopSessions', 'recentReservations', 'pricing'));
    }

    public function updatePricing(Request $request)
    {
        if (!$this->isSuperAdminUser()) {
            return back()->with('error', 'تعديل التسعيرة العامة مخصص للمشرف العام (Super Admin) فقط.');
        }

        $request->validate([
            'ac_price_syp'     => 'required|numeric|min:100',
            'dc_price_syp'     => 'required|numeric|min:100',
            'overstay_fee_syp' => 'required|numeric|min:0',
        ]);

        $first = DB::table('pricing')->first();
        if ($first) {
            DB::table('pricing')->where('id', $first->id)->update([
                'ac_price_syp'     => $request->ac_price_syp,
                'dc_price_syp'     => $request->dc_price_syp,
                'overstay_fee_syp' => $request->overstay_fee_syp,
                'updated_at'       => now(),
            ]);
        } else {
            DB::table('pricing')->insert([
                'ac_price_syp'     => $request->ac_price_syp,
                'dc_price_syp'     => $request->dc_price_syp,
                'overstay_fee_syp' => $request->overstay_fee_syp,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
        }

        return back()->with('success', 'تم تحديث تسعيرة الكيلوواط الساعي وغرامة التأخير بنجاح.');
    }

    public function stationsPage()
    {
        if (!$this->isSuperAdminUser()) {
            return redirect()->route('dashboard')->with('error', 'عذراً، إدارة المحطات مخصصة للمشرف العام (Super Admin) فقط.');
        }
        $stations = Station::with('chargers')->orderBy('id', 'desc')->get();
        return view('stations', compact('stations'));
    }

    public function storeStation(Request $request)
    {
        if (!$this->isSuperAdminUser()) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بإضافة محطات.');
        }

        $request->validate([
            'name'          => 'required|string|max:255',
            'city'          => 'required|string|max:100',
            'address'       => 'required|string|max:255',
            'latitude'      => 'nullable|numeric|between:-90,90',
            'longitude'     => 'nullable|numeric|between:-180,180',
            'working_hours' => 'nullable|string|max:100',
            'facilities'    => 'nullable|string|max:1000',
            'contact_info'  => 'nullable|string|max:255',
            'description'   => 'nullable|string',
            'status'        => 'required|in:Active,Maintenance,Inactive',
        ]);

        Station::create([
            'name'          => $request->name,
            'city'          => $request->city ?? 'دمشق',
            'address'       => $request->address,
            'latitude'      => $request->latitude ?? 33.5138,
            'longitude'     => $request->longitude ?? 36.2765,
            'description'   => $request->description,
            'working_hours' => $request->working_hours ?? '24/7',
            'facilities'    => $request->facilities,
            'contact_info'  => $request->contact_info,
            'status'        => $request->status,
        ]);

        return redirect()->route('stations.page')->with('success', 'تمت إضافة المحطة وتحديد موقعها على الخريطة بنجاح.');
    }

    public function updateStation(Request $request, $id)
    {
        if (!$this->isSuperAdminUser()) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بتعديل المحطات.');
        }

        $request->validate([
            'name'          => 'required|string|max:255',
            'city'          => 'required|string|max:100',
            'address'       => 'required|string|max:255',
            'latitude'      => 'nullable|numeric|between:-90,90',
            'longitude'     => 'nullable|numeric|between:-180,180',
            'working_hours' => 'nullable|string|max:100',
            'facilities'    => 'nullable|string|max:1000',
            'contact_info'  => 'nullable|string|max:255',
            'description'   => 'nullable|string',
            'status'        => 'required|in:Active,Maintenance,Inactive',
        ]);

        $station = Station::findOrFail($id);
        $station->update($request->only([
            'name', 'city', 'address', 'latitude', 'longitude',
            'description', 'working_hours', 'facilities', 'contact_info', 'status',
        ]));

        return redirect()->route('stations.page')->with('success', 'تم تحديث بيانات وموقع المحطة بنجاح.');
    }

    public function editStationPage($id)
    {
        if (!$this->isSuperAdminUser()) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بتعديل المحطات.');
        }
        $station = Station::findOrFail($id);
        return view('edit-station', compact('station'));
    }

    public function destroyStation($id)
    {
        if (!$this->isSuperAdminUser()) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بحذف المحطات.');
        }
        Station::findOrFail($id)->delete();
        return redirect()->route('stations.page')->with('success', 'تم حذف المحطة بنجاح.');
    }

    public function chargersPage()
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بالدخول.');
        }

        $managerStationId = $this->getManagerStationId();
        if ($managerStationId !== null && $managerStationId > 0) {
            $stations = Station::where('id', $managerStationId)->get();
            $chargers = Charger::with(['station', 'connectors'])->where('station_id', $managerStationId)->get();
        } else {
            $stations = Station::all();
            $chargers = Charger::with(['station', 'connectors'])->orderBy('station_id')->get();
        }

        return view('charger', compact('stations', 'chargers'));
    }

    public function reservationsPage()
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بالدخول.');
        }

        $managerStationId = $this->getManagerStationId();
        $query = Reservation::with(['user', 'vehicle', 'station', 'charger'])
            ->orderBy('date', 'desc')
            ->orderBy('start_time', 'desc');

        if ($managerStationId !== null && $managerStationId > 0) {
            $query->where('station_id', $managerStationId);
        }

        $reservations = $query->get();
        return view('reservations', compact('reservations'));
    }

    public function sessionsPage()
    {
        $this->syncRealTimeSessions();

        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بالدخول.');
        }

        $managerStationId = $this->getManagerStationId();

        $needingStopQuery = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.charger'])
            ->where('charging_status', 'InProgress')
            ->whereColumn('current_soc', '>=', 'target_soc');

        $sessionsQuery = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.station', 'reservation.charger', 'payment'])
            ->orderBy('id', 'desc');

        if ($managerStationId !== null && $managerStationId > 0) {
            $needingStopQuery->whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId));
            $sessionsQuery->whereHas('reservation', fn ($q) => $q->where('station_id', $managerStationId));
        }

        $needingStopSessions = $needingStopQuery->get();
        $sessions = $sessionsQuery->get();

        return view('sessions', compact('needingStopSessions', 'sessions'));
    }

    public function usersPage()
    {
        if (!$this->isManagerOrSuperAdmin()) {
            return redirect()->route('user.portal')->with('error', 'غير مصرح لك بالدخول.');
        }

        $stationsMap = Station::pluck('name', 'id')->toArray();

        $users = User::orderBy('id', 'desc')->get()->map(function ($u) use ($stationsMap) {
            $u->no_show_count = $this->getConsecutiveNoShowCount($u->id);
            $u->wallet_balance = Wallet::firstOrCreate(['user_id' => $u->id], ['balance' => 0])->balance;
            $u->station_name = $u->station_id ? ($stationsMap[$u->station_id] ?? 'محطة #' . $u->station_id) : null;
            return $u;
        });

        return view('users', compact('users'));
    }

    public function createUserPage()
    {
        if (!$this->isSuperAdminUser()) {
            return redirect()->route('dashboard')->with('error', 'إضافة الحسابات وتعيين مدراء المحطات مخصص للمشرف العام (Super Admin) فقط.');
        }
        $stations = Station::all();
        return view('add-user', compact('stations'));
    }

    public function storeUser(Request $request)
    {
        if (!$this->isSuperAdminUser()) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بإضافة مستخدمين.');
        }

        $request->validate([
            'full_name'  => 'required|string|max:255',
            'email'      => 'required|email|unique:users,email',
            'phone'      => 'nullable|string|unique:users,phone',
            'password'   => 'required|min:6',
            'role_type'  => 'required|in:0,1,2',
            'station_id' => 'required_if:role_type,1|nullable|exists:stations,id',
        ], [
            'station_id.required_if' => 'يرجى تحديد المحطة التي سيشرف عليها مدير المحطة.',
        ]);

        $roleType = (int) $request->role_type;

        $u = new User();
        $u->full_name  = $request->full_name;
        $u->email      = strtolower(trim($request->email));
        $u->phone      = $request->phone;
        $u->password   = Hash::make($request->password);
        $u->status     = 'active';
        $u->is_admin   = $roleType;
        $u->station_id = ($roleType === 1) ? $request->station_id : null;
        $u->save();

        $this->syncSpatieRoleForUser($u, $roleType);
        Wallet::firstOrCreate(['user_id' => $u->id], ['balance' => 0]);

        return redirect()->route('users.page')->with('success', 'تم إنشاء الحساب وتحديد الصلاحية والمحطة بنجاح.');
    }

    public function editUserPage($id)
    {
        if (!$this->isSuperAdminUser()) {
            return redirect()->route('dashboard')->with('error', 'تعديل بيانات وصلاحيات المستخدمين مخصص للمشرف العام فقط.');
        }
        $user = User::findOrFail($id);
        $stations = Station::all();
        return view('edit-user', compact('user', 'stations'));
    }

    public function updateUser(Request $request, $id)
    {
        if (!$this->isSuperAdminUser()) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بتعديل المستخدمين.');
        }

        $request->validate([
            'full_name'  => 'required|string|max:255',
            'email'      => 'required|email|unique:users,email,' . $id,
            'phone'      => 'nullable|string|unique:users,phone,' . $id,
            'password'   => 'nullable|string|min:6',
            'role_type'  => 'required|in:0,1,2',
            'station_id' => 'required_if:role_type,1|nullable|exists:stations,id',
        ], [
            'station_id.required_if' => 'يرجى تحديد المحطة التي سيشرف عليها مدير المحطة.',
            'password.min'           => 'كلمة المرور الجديدة يجب ألا تقل عن 6 محارف.',
        ]);

        $user = User::findOrFail($id);
        $roleType = (int) $request->role_type;

        $user->full_name  = $request->full_name;
        $user->email      = strtolower(trim($request->email));
        $user->phone      = $request->phone;
        $user->status     = $request->input('status', $user->status);
        $user->is_admin   = $roleType;
        $user->station_id = ($roleType === 1) ? $request->station_id : null;

        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
        }

        $user->save();

        $this->syncSpatieRoleForUser($user, $roleType);

        return redirect()->route('users.page')->with('success', 'تم تحديث بيانات وصلاحيات ومحطة المستخدم بنجاح.');
    }
}
