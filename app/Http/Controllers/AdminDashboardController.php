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
use Spatie\Permission\PermissionRegistrar;

class AdminDashboardController extends Controller
{
    use PortalHelpers;

    private function canAccessAdminPanel(): bool
    {
        $user = auth()->user();
        if (!$user) {
            return false;
        }

        if ($this->isManagerOrSuperAdmin()) {
            return true;
        }

        $roleNames = DB::table('model_has_roles')
            ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
            ->where('model_has_roles.model_id', $user->id)
            ->pluck('roles.name')
            ->toArray();

        if (!empty($roleNames)) {
            return count(array_diff($roleNames, ['ev-user'])) > 0;
        }

        return false;
    }

    private function userHasPermission(string $permission): bool
    {
        $user = auth()->user();
        if (!$user) {
            return false;
        }

        if ($this->isSuperAdminUser()) {
            return true;
        }

        $roleIds = DB::table('model_has_roles')
            ->where('model_id', $user->id)
            ->pluck('role_id');

        if ($roleIds->isNotEmpty()) {
            $hasRolePerm = DB::table('role_has_permissions')
                ->join('permissions', 'role_has_permissions.permission_id', '=', 'permissions.id')
                ->whereIn('role_has_permissions.role_id', $roleIds)
                ->where('permissions.name', $permission)
                ->exists();

            if ($hasRolePerm) {
                return true;
            }

            return DB::table('model_has_permissions')
                ->join('permissions', 'model_has_permissions.permission_id', '=', 'permissions.id')
                ->where('model_has_permissions.model_id', $user->id)
                ->where('permissions.name', $permission)
                ->exists();
        }

        // دعم افتراضي لحسابات مدراء المحطات القديمة غير المربوطة بعد في جدول model_has_roles
        if ((int) $user->getRawOriginal('is_admin') === 1) {
            $legacyManagerPerms = [
                'users.view', 'stations.view', 'chargers.view', 'chargers.create', 'chargers.update',
                'reservations.view', 'reservations.update', 'sessions.view', 'sessions.create', 'sessions.update',
                'payments.view', 'payments.create', 'reports.view',
            ];

            return in_array($permission, $legacyManagerPerms, true);
        }

        return false;
    }

    private function getScopedStationId(): ?int
    {
        $user = auth()->user();
        if (!$user || $this->isSuperAdminUser()) {
            return null;
        }

        $roleNames = DB::table('model_has_roles')
            ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
            ->where('model_has_roles.model_id', $user->id)
            ->pluck('roles.name')
            ->toArray();

        if (in_array('station-manager', $roleNames, true)) {
            return $user->station_id ? (int) $user->station_id : -1;
        }

        if (empty($roleNames) && (int) $user->getRawOriginal('is_admin') === 1) {
            return $user->station_id ? (int) $user->station_id : -1;
        }

        return null;
    }

    private function getRolesWithPermissions()
    {
        $guard = DB::table('roles')->value('guard_name') ?? 'web';

        foreach (['super-admin', 'station-manager', 'support-staff', 'ev-user'] as $coreRole) {
            if (!DB::table('roles')->where('name', $coreRole)->exists()) {
                DB::table('roles')->insert([
                    'name'       => $coreRole,
                    'guard_name' => $guard,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $labels = [
            'ev-user'         => '🚗 مستخدم عادي (سائق — ev-user)',
            'station-manager' => '🛠️ مدير محطة محددة (station-manager)',
            'support-staff'   => '🎧 موظف دعم فني (support-staff)',
            'super-admin'     => '👑 مشرف عام (Super Admin — جميع المحطات)',
        ];

        $priority = [
            'ev-user'         => 1,
            'station-manager' => 2,
            'support-staff'   => 3,
            'super-admin'     => 4,
        ];

        return DB::table('roles')
            ->orderBy('id')
            ->get()
            ->map(function ($role) use ($labels, $priority) {
                $permissions = DB::table('role_has_permissions')
                    ->join('permissions', 'role_has_permissions.permission_id', '=', 'permissions.id')
                    ->where('role_has_permissions.role_id', $role->id)
                    ->orderBy('permissions.name')
                    ->pluck('permissions.name')
                    ->values()
                    ->toArray();

                return (object) [
                    'id'          => $role->id,
                    'name'        => $role->name,
                    'label'       => $labels[$role->name] ?? ('🛡️ دور مخصص: ' . $role->name),
                    'permissions' => $permissions,
                    'sort_order'  => $priority[$role->name] ?? 99,
                ];
            })
            ->sortBy('sort_order')
            ->values();
    }

    private function assignSpatieRoleByName(User $user, string $roleName): void
    {
        $roleRow = DB::table('roles')->where('name', $roleName)->first();
        if (!$roleRow) {
            return;
        }

        DB::table('model_has_roles')->where('model_id', $user->id)->delete();
        DB::table('model_has_roles')->insert([
            'role_id'    => $roleRow->id,
            'model_type' => User::class,
            'model_id'   => $user->id,
        ]);

        if (class_exists(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function dashboardPage()
    {
        $this->syncRealTimeSessions();

        if (!$this->canAccessAdminPanel()) {
            return redirect()->route('user.portal');
        }

        $scopedStationId = $this->getScopedStationId();
        $pricing = $this->getPricingSettings();

        if ($scopedStationId !== null) {
            $stats = [
                'users_count'        => User::count(),
                'stations_count'     => $scopedStationId > 0 ? 1 : 0,
                'chargers_count'     => Charger::where('station_id', $scopedStationId)->count(),
                'reservations_count' => Reservation::where('station_id', $scopedStationId)->count(),
                'active_sessions'    => ChargingSession::where('charging_status', 'InProgress')
                                            ->whereHas('reservation', fn ($q) => $q->where('station_id', $scopedStationId))->count(),
                'total_energy'       => round(ChargingSession::whereHas('reservation', fn ($q) => $q->where('station_id', $scopedStationId))->sum('energy_delivered_kwh'), 2),
                'total_revenue'      => round(Payment::where('status', 'Paid')
                                            ->whereHas('session.reservation', fn ($q) => $q->where('station_id', $scopedStationId))->sum('total_amount'), 0),
            ];

            $needingStopSessions = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.charger'])
                ->where('charging_status', 'InProgress')
                ->whereColumn('current_soc', '>=', 'target_soc')
                ->whereHas('reservation', fn ($q) => $q->where('station_id', $scopedStationId))
                ->get();

            $recentReservations = Reservation::with(['user', 'station', 'charger'])
                ->where('station_id', $scopedStationId)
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
        if (!$this->userHasPermission('pricing.update')) {
            return back()->with('error', 'عذراً، لا تملك صلاحية تعديل التسعيرة العامة (pricing.update).');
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
        $canManageStations = $this->userHasPermission('stations.create')
            || $this->userHasPermission('stations.update')
            || $this->userHasPermission('stations.delete')
            || ($this->userHasPermission('stations.view') && $this->getScopedStationId() === null);

        if (!$canManageStations) {
            return redirect()->route('dashboard')->with('error', 'عذراً، لا تملك صلاحية الوصول إلى إدارة المحطات.');
        }

        $stations = Station::with('chargers')->orderBy('id', 'desc')->get();
        return view('stations', compact('stations'));
    }

    public function storeStation(Request $request)
    {
        if (!$this->userHasPermission('stations.create')) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بإضافة محطات (stations.create).');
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
        if (!$this->userHasPermission('stations.update')) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بتعديل المحطات (stations.update).');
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
        if (!$this->userHasPermission('stations.update')) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بتعديل المحطات (stations.update).');
        }
        $station = Station::findOrFail($id);
        return view('edit-station', compact('station'));
    }

    public function destroyStation($id)
    {
        if (!$this->userHasPermission('stations.delete')) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بحذف المحطات (stations.delete).');
        }
        Station::findOrFail($id)->delete();
        return redirect()->route('stations.page')->with('success', 'تم حذف المحطة بنجاح.');
    }

    public function chargersPage()
    {
        if (!$this->canAccessAdminPanel() || !$this->userHasPermission('chargers.view')) {
            $redirectRoute = $this->canAccessAdminPanel() ? 'dashboard' : 'user.portal';
            return redirect()->route($redirectRoute)->with('error', 'غير مصرح لك بعرض الشواحن (chargers.view).');
        }

        $scopedStationId = $this->getScopedStationId();
        if ($scopedStationId !== null) {
            $stations = Station::where('id', $scopedStationId)->get();
            $chargers = Charger::with(['station', 'connectors'])->where('station_id', $scopedStationId)->get();
        } else {
            $stations = Station::all();
            $chargers = Charger::with(['station', 'connectors'])->orderBy('station_id')->get();
        }

        return view('charger', compact('stations', 'chargers'));
    }

    public function reservationsPage()
    {
        if (!$this->canAccessAdminPanel() || !$this->userHasPermission('reservations.view')) {
            $redirectRoute = $this->canAccessAdminPanel() ? 'dashboard' : 'user.portal';
            return redirect()->route($redirectRoute)->with('error', 'غير مصرح لك بعرض الحجوزات (reservations.view).');
        }

        $scopedStationId = $this->getScopedStationId();
        $query = Reservation::with(['user', 'vehicle', 'station', 'charger'])
            ->orderBy('date', 'desc')
            ->orderBy('start_time', 'desc');

        if ($scopedStationId !== null) {
            $query->where('station_id', $scopedStationId);
        }

        $reservations = $query->get();
        return view('reservations', compact('reservations'));
    }

    public function sessionsPage()
    {
        $this->syncRealTimeSessions();

        if (!$this->canAccessAdminPanel() || !$this->userHasPermission('sessions.view')) {
            $redirectRoute = $this->canAccessAdminPanel() ? 'dashboard' : 'user.portal';
            return redirect()->route($redirectRoute)->with('error', 'غير مصرح لك بعرض جلسات الشحن (sessions.view).');
        }

        $scopedStationId = $this->getScopedStationId();

        $needingStopQuery = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.charger'])
            ->where('charging_status', 'InProgress')
            ->whereColumn('current_soc', '>=', 'target_soc');

        $sessionsQuery = ChargingSession::with(['reservation.user', 'reservation.vehicle', 'reservation.station', 'reservation.charger', 'payment'])
            ->orderBy('id', 'desc');

        if ($scopedStationId !== null) {
            $needingStopQuery->whereHas('reservation', fn ($q) => $q->where('station_id', $scopedStationId));
            $sessionsQuery->whereHas('reservation', fn ($q) => $q->where('station_id', $scopedStationId));
        }

        $needingStopSessions = $needingStopQuery->get();
        $sessions = $sessionsQuery->get();

        return view('sessions', compact('needingStopSessions', 'sessions'));
    }

    public function usersPage()
    {
        if (!$this->canAccessAdminPanel() || !$this->userHasPermission('users.view')) {
            $redirectRoute = $this->canAccessAdminPanel() ? 'dashboard' : 'user.portal';
            return redirect()->route($redirectRoute)->with('error', 'غير مصرح لك بعرض المستخدمين (users.view).');
        }

        $stationsMap = Station::pluck('name', 'id')->toArray();
        $userRolesMap = DB::table('model_has_roles')
            ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
            ->select('model_has_roles.model_id', 'roles.name')
            ->get()
            ->groupBy('model_id');

        $users = User::orderBy('id', 'desc')->get()->map(function ($u) use ($stationsMap, $userRolesMap) {
            $u->no_show_count = $this->getConsecutiveNoShowCount($u->id);
            $u->wallet_balance = Wallet::firstOrCreate(['user_id' => $u->id], ['balance' => 0])->balance;
            $u->station_name = $u->station_id ? ($stationsMap[$u->station_id] ?? 'محطة #' . $u->station_id) : null;

            $assigned = isset($userRolesMap[$u->id]) ? $userRolesMap[$u->id]->pluck('name')->toArray() : [];
            if (empty($assigned)) {
                $raw = (int) $u->getRawOriginal('is_admin');
                $assigned = [$raw === 2 ? 'super-admin' : ($raw === 1 ? 'station-manager' : 'ev-user')];
            }
            $u->role_names = $assigned;
            $u->primary_role = $assigned[0];

            return $u;
        });

        return view('users', compact('users'));
    }

    public function createUserPage()
    {
        if (!$this->userHasPermission('users.create')) {
            return redirect()->route('dashboard')->with('error', 'إضافة الحسابات وتعيين الأدوار يتطلب صلاحية users.create.');
        }

        $stations = Station::all();
        $roles = $this->getRolesWithPermissions();

        return view('add-user', compact('stations', 'roles'));
    }

    public function storeUser(Request $request)
    {
        if (!$this->userHasPermission('users.create')) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بإضافة مستخدمين (users.create).');
        }

        $request->validate([
            'full_name'  => 'required|string|max:255',
            'email'      => 'required|email|unique:users,email',
            'phone'      => 'nullable|string|unique:users,phone',
            'password'   => 'required|min:6',
            'role_name'  => 'required|string|exists:roles,name',
            'station_id' => 'required_if:role_name,station-manager|nullable|exists:stations,id',
        ], [
            'role_name.required'     => 'يرجى اختيار الدور في النظام.',
            'role_name.exists'       => 'الدور المختار غير موجود في نظام الصلاحيات.',
            'station_id.required_if' => 'يرجى تحديد المحطة التي سيشرف عليها مدير المحطة.',
        ]);

        $roleName = trim($request->role_name);
        $isAdminLevel = match ($roleName) {
            'super-admin' => 2,
            'ev-user'     => 0,
            default       => 1,
        };

        $u = new User();
        $u->full_name  = $request->full_name;
        $u->email      = strtolower(trim($request->email));
        $u->phone      = $request->phone;
        $u->password   = Hash::make($request->password);
        $u->status     = 'active';
        $u->is_admin   = $isAdminLevel;
        $u->station_id = ($roleName === 'station-manager') ? $request->station_id : null;
        $u->save();

        $this->assignSpatieRoleByName($u, $roleName);
        Wallet::firstOrCreate(['user_id' => $u->id], ['balance' => 0]);

        return redirect()->route('users.page')->with('success', "تم إنشاء الحساب وربطه بالدور ({$roleName}) وصلاحياته بنجاح.");
    }

    public function editUserPage($id)
    {
        if (!$this->userHasPermission('users.update')) {
            return redirect()->route('dashboard')->with('error', 'تعديل بيانات وصلاحيات المستخدمين يتطلب صلاحية users.update.');
        }

        $user = User::findOrFail($id);
        $stations = Station::all();
        $roles = $this->getRolesWithPermissions();

        $currentRoleName = DB::table('model_has_roles')
            ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
            ->where('model_has_roles.model_id', $user->id)
            ->value('roles.name');

        if (!$currentRoleName) {
            $rawAdmin = (int) $user->getRawOriginal('is_admin');
            $currentRoleName = match ($rawAdmin) {
                2       => 'super-admin',
                1       => 'station-manager',
                default => 'ev-user',
            };
        }

        return view('edit-user', compact('user', 'stations', 'roles', 'currentRoleName'));
    }

    public function updateUser(Request $request, $id)
    {
        if (!$this->userHasPermission('users.update')) {
            return redirect()->route('dashboard')->with('error', 'غير مصرح لك بتعديل المستخدمين (users.update).');
        }

        $request->validate([
            'full_name'  => 'required|string|max:255',
            'email'      => 'required|email|unique:users,email,' . $id,
            'phone'      => 'nullable|string|unique:users,phone,' . $id,
            'password'   => 'nullable|string|min:6',
            'role_name'  => 'required|string|exists:roles,name',
            'station_id' => 'required_if:role_name,station-manager|nullable|exists:stations,id',
        ], [
            'role_name.required'     => 'يرجى اختيار الدور في النظام.',
            'role_name.exists'       => 'الدور المختار غير موجود في نظام الصلاحيات.',
            'station_id.required_if' => 'يرجى تحديد المحطة التي سيشرف عليها مدير المحطة.',
            'password.min'           => 'كلمة المرور الجديدة يجب ألا تقل عن 6 محارف.',
        ]);

        $user = User::findOrFail($id);
        $roleName = trim($request->role_name);
        $isAdminLevel = match ($roleName) {
            'super-admin' => 2,
            'ev-user'     => 0,
            default       => 1,
        };

        $user->full_name  = $request->full_name;
        $user->email      = strtolower(trim($request->email));
        $user->phone      = $request->phone;
        $user->status     = $request->input('status', $user->status);
        $user->is_admin   = $isAdminLevel;
        $user->station_id = ($roleName === 'station-manager') ? $request->station_id : null;

        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
        }

        $user->save();

        $this->assignSpatieRoleByName($user, $roleName);

        return redirect()->route('users.page')->with('success', "تم تحديث بيانات الحساب وتعيين الدور ({$roleName}) وصلاحياته بنجاح.");
    }
}
