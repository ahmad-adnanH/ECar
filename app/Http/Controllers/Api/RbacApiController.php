<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Wallet;
use App\Traits\ApiPortalHelpers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;

class RbacApiController extends Controller
{
    use ApiPortalHelpers;

    private function ensureRbacDefaults(): string
    {
        $guard = DB::table('roles')->value('guard_name') ?? 'web';

        $defaultPermissions = [
            'users.view', 'users.create', 'users.update', 'users.delete',
            'stations.view', 'stations.create', 'stations.update', 'stations.delete',
            'chargers.view', 'chargers.create', 'chargers.update', 'chargers.delete',
            'reservations.view', 'reservations.create', 'reservations.update', 'reservations.delete',
            'sessions.view', 'sessions.create', 'sessions.update', 'sessions.delete',
            'pricing.view', 'pricing.create', 'pricing.update', 'pricing.delete',
            'payments.view', 'payments.create', 'payments.update', 'payments.delete',
            'tickets.view', 'tickets.create', 'tickets.update', 'tickets.delete',
            'roles.view', 'roles.create', 'roles.update', 'roles.delete',
            'reports.view',
        ];

        foreach ($defaultPermissions as $permName) {
            if (!DB::table('permissions')->where('name', $permName)->exists()) {
                DB::table('permissions')->insert([
                    'name'       => $permName,
                    'guard_name' => $guard,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $fixedRoles = [
            'super-admin'     => $defaultPermissions,
            'station-manager' => [
                'users.view', 'stations.view', 'chargers.view', 'chargers.create', 'chargers.update',
                'reservations.view', 'reservations.update', 'sessions.view', 'sessions.create', 'sessions.update',
                'payments.view', 'payments.create', 'reports.view',
            ],
            'support-staff'   => [
                'users.view', 'reservations.view', 'sessions.view',
                'tickets.view', 'tickets.update',
            ],
            'ev-user'         => [
                'stations.view', 'chargers.view', 'reservations.view', 'reservations.create',
                'sessions.view', 'payments.view', 'payments.create', 'tickets.view', 'tickets.create',
            ],
        ];

        foreach ($fixedRoles as $roleName => $perms) {
            $roleRow = DB::table('roles')->where('name', $roleName)->first();
            $roleId = $roleRow ? $roleRow->id : DB::table('roles')->insertGetId([
                'name'       => $roleName,
                'guard_name' => $guard,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (!DB::table('role_has_permissions')->where('role_id', $roleId)->exists()) {
                $permIds = DB::table('permissions')->whereIn('name', $perms)->pluck('id');
                foreach ($permIds as $pid) {
                    DB::table('role_has_permissions')->updateOrInsert([
                        'role_id'       => $roleId,
                        'permission_id' => $pid,
                    ]);
                }
            }
        }

        return $guard;
    }

    public function adminsIndex(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'users.view')) {
            return $this->errorResponse('غير مصرح لك بعرض حسابات الإدارة.', 403);
        }

        $this->ensureRbacDefaults();

        $admins = User::where('is_admin', '>=', 1)
            ->orderBy('id', 'desc')
            ->get()
            ->map(function ($admin) {
                $roleNames = DB::table('model_has_roles')
                    ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
                    ->where('model_has_roles.model_id', $admin->id)
                    ->pluck('roles.name')
                    ->toArray();

                if (empty($roleNames)) {
                    $roleNames = [(int) $admin->getRawOriginal('is_admin') === 2 ? 'super-admin' : 'station-manager'];
                }

                return [
                    'id'         => $admin->id,
                    'full_name'  => $admin->full_name,
                    'email'      => $admin->email,
                    'phone'      => $admin->phone,
                    'status'     => $admin->status,
                    'is_admin'   => (int) $admin->getRawOriginal('is_admin'),
                    'station_id' => $admin->station_id,
                    'roles'      => $roleNames,
                    'created_at' => $admin->created_at,
                ];
            });

        return $this->successResponse('تم جلب قائمة حسابات الإدارة بنجاح.', $admins);
    }

    public function storeAdmin(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'users.create')) {
            return $this->errorResponse('إنشاء حسابات الإدارة مخصص لمن يملك صلاحية users.create.', 403);
        }

        $this->ensureRbacDefaults();

        $request->validate([
            'full_name'  => 'required|string|max:255',
            'email'      => 'required|email|unique:users,email',
            'phone'      => 'nullable|string|unique:users,phone',
            'password'   => 'required|string|min:6',
            'role'       => 'required|string|exists:roles,name',
            'station_id' => 'required_if:role,station-manager|nullable|exists:stations,id',
        ]);

        $isAdminLevel = match ($request->role) {
            'super-admin' => 2,
            'ev-user'     => 0,
            default       => 1,
        };

        $admin = new User();
        $admin->full_name  = $request->full_name;
        $admin->email      = strtolower(trim($request->email));
        $admin->phone      = $request->phone;
        $admin->password   = Hash::make($request->password);
        $admin->status     = 'active';
        $admin->is_admin   = $isAdminLevel;
        $admin->station_id = ($request->role === 'station-manager') ? $request->station_id : null;
        $admin->save();

        $roleRow = DB::table('roles')->where('name', $request->role)->first();
        if ($roleRow) {
            DB::table('model_has_roles')->updateOrInsert([
                'role_id'    => $roleRow->id,
                'model_type' => User::class,
                'model_id'   => $admin->id,
            ]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        Wallet::firstOrCreate(['user_id' => $admin->id], ['balance' => 0]);

        return $this->successResponse('تم إنشاء الحساب الإداري وتعيين الدور بنجاح.', [
            'id'         => $admin->id,
            'full_name'  => $admin->full_name,
            'email'      => $admin->email,
            'role'       => $request->role,
            'station_id' => $admin->station_id,
        ], 201);
    }

    public function updateAdminRoles(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'users.update')) {
            return $this->errorResponse('تعديل أدوار المشرفين غير مصرح به.', 403);
        }

        $this->ensureRbacDefaults();

        $request->validate([
            'roles'      => 'required|array|min:1',
            'roles.*'    => 'string|exists:roles,name',
            'station_id' => 'nullable|exists:stations,id',
        ]);

        $admin = User::findOrFail($id);
        $rolesList = $request->roles;

        $isAdminLevel = in_array('super-admin', $rolesList, true)
            ? 2
            : (count(array_diff($rolesList, ['ev-user'])) > 0 ? 1 : 0);

        $admin->is_admin = $isAdminLevel;
        if ($request->has('station_id')) {
            $admin->station_id = in_array('station-manager', $rolesList, true) ? $request->station_id : null;
        }
        $admin->save();

        DB::table('model_has_roles')->where('model_id', $admin->id)->delete();
        $roleIds = DB::table('roles')->whereIn('name', $rolesList)->pluck('id');
        foreach ($roleIds as $rid) {
            DB::table('model_has_roles')->insert([
                'role_id'    => $rid,
                'model_type' => User::class,
                'model_id'   => $admin->id,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse('تم تحديث أدوار وصلاحيات الحساب الإداري بنجاح.', [
            'id'         => $admin->id,
            'full_name'  => $admin->full_name,
            'roles'      => $rolesList,
            'station_id' => $admin->station_id,
        ]);
    }

    public function destroyAdmin(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'users.delete')) {
            return $this->errorResponse('حذف الحسابات الإدارية غير مصرح به.', 403);
        }

        $admin = User::findOrFail($id);

        if ((int) $admin->id === (int) $request->user()->id) {
            return $this->errorResponse('لا يمكنك تعطيل أو حذف حسابك الإداري الحالي.', 400);
        }

        $admin->update(['status' => 'deleted', 'is_admin' => 0]);
        DB::table('model_has_roles')->where('model_id', $admin->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse('تم تعطيل الحساب الإداري وسحب صلاحياته بنجاح.');
    }

    public function permissionsIndex(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'roles.view')) {
            return $this->errorResponse('غير مصرح لك بعرض قائمة الصلاحيات.', 403);
        }

        $this->ensureRbacDefaults();

        $grouped = DB::table('permissions')
            ->orderBy('id')
            ->get()
            ->groupBy(function ($perm) {
                return explode('.', $perm->name)[0] ?? 'general';
            });

        return $this->successResponse('تم جلب كافة الصلاحيات مجمعة حسب المورد بنجاح.', $grouped);
    }

    public function rolesIndex(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'roles.view')) {
            return $this->errorResponse('غير مصرح لك بعرض الأدوار.', 403);
        }

        $this->ensureRbacDefaults();

        $roles = DB::table('roles')->orderBy('id')->get()->map(function ($role) {
            $perms = DB::table('role_has_permissions')
                ->join('permissions', 'role_has_permissions.permission_id', '=', 'permissions.id')
                ->where('role_has_permissions.role_id', $role->id)
                ->pluck('permissions.name');

            return [
                'id'          => $role->id,
                'name'        => $role->name,
                'is_default'  => in_array($role->name, ['super-admin', 'station-manager', 'support-staff', 'ev-user'], true),
                'permissions' => $perms,
            ];
        });

        return $this->successResponse('تم جلب قائمة الأدوار وصلاحياتها بنجاح.', $roles);
    }

    public function storeRole(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'roles.create')) {
            return $this->errorResponse('إنشاء الأدوار غير مصرح به.', 403);
        }

        $guard = $this->ensureRbacDefaults();

        $request->validate([
            'name'          => 'required|string|max:100|unique:roles,name',
            'permissions'   => 'required|array|min:1',
            'permissions.*' => 'string|exists:permissions,name',
        ]);

        $roleId = DB::table('roles')->insertGetId([
            'name'       => trim($request->name),
            'guard_name' => $guard,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permIds = DB::table('permissions')->whereIn('name', $request->permissions)->pluck('id');
        foreach ($permIds as $pid) {
            DB::table('role_has_permissions')->insert([
                'role_id'       => $roleId,
                'permission_id' => $pid,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse('تم إنشاء الدور المخصص وربط الصلاحيات بنجاح.', [
            'id'          => $roleId,
            'name'        => trim($request->name),
            'permissions' => $request->permissions,
        ], 201);
    }

    public function updateRole(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'roles.update')) {
            return $this->errorResponse('تعديل الأدوار غير مصرح به.', 403);
        }

        $this->ensureRbacDefaults();
        $role = DB::table('roles')->where('id', $id)->first();
        if (!$role) {
            return $this->errorResponse('الدور غير موجود.', 404);
        }

        $request->validate([
            'name'          => 'sometimes|string|max:100|unique:roles,name,' . $role->id,
            'permissions'   => 'sometimes|array|min:1',
            'permissions.*' => 'string|exists:permissions,name',
        ]);

        $fixedNames = ['super-admin', 'station-manager', 'support-staff', 'ev-user'];
        if ($request->filled('name') && in_array($role->name, $fixedNames, true) && $request->name !== $role->name) {
            return $this->errorResponse('لا يمكن تغيير اسم الأدوار الافتراضية الثابتة في النظام.', 422);
        }

        $newName = $request->filled('name') ? trim($request->name) : $role->name;
        DB::table('roles')->where('id', $role->id)->update([
            'name'       => $newName,
            'updated_at' => now(),
        ]);

        if ($request->has('permissions')) {
            DB::table('role_has_permissions')->where('role_id', $role->id)->delete();
            $permIds = DB::table('permissions')->whereIn('name', $request->permissions)->pluck('id');
            foreach ($permIds as $pid) {
                DB::table('role_has_permissions')->insert([
                    'role_id'       => $role->id,
                    'permission_id' => $pid,
                ]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $updatedPerms = DB::table('role_has_permissions')
            ->join('permissions', 'role_has_permissions.permission_id', '=', 'permissions.id')
            ->where('role_has_permissions.role_id', $role->id)
            ->pluck('permissions.name');

        return $this->successResponse('تم تحديث الدور وصلاحياته بنجاح.', [
            'id'          => $role->id,
            'name'        => $newName,
            'permissions' => $updatedPerms,
        ]);
    }

    public function destroyRole(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'roles.delete')) {
            return $this->errorResponse('حذف الأدوار غير مصرح به.', 403);
        }

        $this->ensureRbacDefaults();
        $role = DB::table('roles')->where('id', $id)->first();
        if (!$role) {
            return $this->errorResponse('الدور غير موجود.', 404);
        }

        $fixedNames = ['super-admin', 'station-manager', 'support-staff', 'ev-user'];
        if (in_array($role->name, $fixedNames, true)) {
            return $this->errorResponse('لا يمكن حذف الأدوار الافتراضية الأساسية للنظام.', 422);
        }

        $hasAssignedUsers = DB::table('model_has_roles')->where('role_id', $role->id)->exists();
        if ($hasAssignedUsers) {
            return $this->errorResponse('لا يمكن حذف هذا الدور لأنه مرتبط بمستخدمين حاليين (FR-012).', 422);
        }

        DB::table('role_has_permissions')->where('role_id', $role->id)->delete();
        DB::table('roles')->where('id', $role->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse('تم حذف الدور المخصص بنجاح.');
    }
}
