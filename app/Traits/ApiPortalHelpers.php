<?php

namespace App\Traits;

use App\Models\Reservation;
use App\Models\User;
use App\Services\ChargingAutomationService;

trait ApiPortalHelpers
{
    protected function successResponse(string $message, $data = [], int $status = 200)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ], $status);
    }

    protected function errorResponse(string $message, int $status = 400, $errors = [])
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors'  => $errors,
        ], $status);
    }

    protected function getPricingSettings(): object
    {
        return app(ChargingAutomationService::class)->getPricingSettings();
    }

    protected function isSuperAdmin(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return ((int) $user->getRawOriginal('is_admin') === 2)
            || in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com'])
            || (method_exists($user, 'hasRole') && $user->hasRole('super-admin'));
    }

    protected function hasAdminPermission(?User $user, string $permission): bool
    {
        if (!$user) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return method_exists($user, 'can') && $user->can($permission);
    }

    protected function isManagerOrAdmin(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return ((int) $user->getRawOriginal('is_admin') >= 1)
            || in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com'])
            || (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super-admin', 'station-manager']))
            || (method_exists($user, 'getAllPermissions') && $user->getAllPermissions()->isNotEmpty() && !$user->hasRole('ev-user'));
    }

    protected function canAccessSupportTickets(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $this->isSuperAdmin($user)
            || $this->hasAdminPermission($user, 'tickets.view')
            || (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super-admin', 'support-staff']));
    }

    protected function getManagerStationId(?User $user): ?int
    {
        if ($this->isSuperAdmin($user)) {
            return null;
        }

        if ($user && ((int) $user->getRawOriginal('is_admin') === 1 || (method_exists($user, 'hasRole') && $user->hasRole('station-manager')))) {
            return $user->station_id ? (int) $user->station_id : -1;
        }

        return null;
    }

    protected function canManageStation(?User $user, ?int $stationId): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        $managerStationId = $this->getManagerStationId($user);
        if ($managerStationId === null) {
            return true;
        }

        return $managerStationId > 0 && (int) $stationId === $managerStationId;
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
