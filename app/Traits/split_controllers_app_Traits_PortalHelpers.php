<?php

namespace App\Traits;

use App\Models\Reservation;
use App\Models\User;
use App\Services\ChargingAutomationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

trait PortalHelpers
{
    protected function ensureNotificationColumns(): void
    {
        // الجداول والأعمدة مُدارة عبر Migrations والتوقيت مُثبت مركزياً في AppServiceProvider
    }

    protected function getPricingSettings(): object
    {
        return app(ChargingAutomationService::class)->getPricingSettings();
    }

    protected function isSuperAdminUser(): bool
    {
        $user = auth()->user();
        return $user && (
            ((int) $user->getRawOriginal('is_admin') === 2) ||
            in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com']) ||
            (method_exists($user, 'hasRole') && $user->hasRole('super-admin'))
        );
    }

    protected function isSupportOrSuperAdmin(): bool
    {
        $user = auth()->user();
        return $this->isSuperAdminUser() || ($user && method_exists($user, 'hasRole') && $user->hasRole('support-staff'));
    }

    protected function isManagerOrSuperAdmin(): bool
    {
        $user = auth()->user();
        return $user && (
            ((int) $user->getRawOriginal('is_admin') >= 1) ||
            in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com']) ||
            (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super-admin', 'station-manager', 'support-staff']))
        );
    }

    protected function getManagerStationId(): ?int
    {
        if ($this->isSuperAdminUser()) {
            return null;
        }
        $user = auth()->user();
        return ($user && (int) $user->getRawOriginal('is_admin') === 1 && $user->station_id)
            ? (int) $user->station_id
            : -1;
    }

    protected function canManageStation(?int $stationId): bool
    {
        if ($this->isSuperAdminUser()) {
            return true;
        }
        $managerStationId = $this->getManagerStationId();
        return $managerStationId !== null && $managerStationId > 0 && (int) $stationId === $managerStationId;
    }

    protected function syncSpatieRoleForUser(User $user, int $roleType): void
    {
        try {
            if (Schema::hasTable('roles') && Schema::hasTable('model_has_roles')) {
                $roleName = match ($roleType) {
                    2       => 'super-admin',
                    1       => 'station-manager',
                    default => 'ev-user',
                };
                $roleRow = DB::table('roles')->where('name', $roleName)->first();
                if ($roleRow) {
                    DB::table('model_has_roles')->where('model_id', $user->id)->delete();
                    DB::table('model_has_roles')->insert([
                        'role_id'    => $roleRow->id,
                        'model_type' => User::class,
                        'model_id'   => $user->id,
                    ]);
                    app(PermissionRegistrar::class)->forgetCachedPermissions();
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Role sync warning: ' . $e->getMessage());
        }
    }

    protected function getConsecutiveNoShowCount($userId): int
    {
        $reservations = Reservation::where('user_id', $userId)
            ->whereIn('status', ['Completed', 'NoShow', 'Cancelled'])
            ->orderBy('id', 'desc')
            ->get();

        $count = 0;
        foreach ($reservations as $res) {
            if ($res->status === 'Completed' || in_array($res->cancellation_reason, ['ClearedBySession', 'ResetByAdmin'])) {
                break;
            }
            if (
                $res->status === 'NoShow' ||
                in_array($res->cancellation_reason, ['LateCancellation', 'LateArrival'])
            ) {
                $count++;
            }
        }

        return $count;
    }

    protected function releaseChargerIfNoOtherBookings(int $chargerId): void
    {
        app(ChargingAutomationService::class)->releaseChargerIfNoOtherBookings($chargerId);
    }

    protected function syncRealTimeSessions(): void
    {
        app(ChargingAutomationService::class)->syncRealTimeSessions();
    }
}
