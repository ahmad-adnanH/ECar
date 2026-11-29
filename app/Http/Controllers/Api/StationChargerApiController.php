<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Charger;
use App\Models\Connector;
use App\Models\Review;
use App\Models\Station;
use App\Services\ChargingAutomationService;
use App\Traits\ApiPortalHelpers;
use Illuminate\Http\Request;

class StationChargerApiController extends Controller
{
    use ApiPortalHelpers;

    public function stations(Request $request)
    {
        $query = Station::with(['chargers.connectors'])->where('status', 'Active');

        if ($request->filled('city')) {
            $query->where('city', $request->city);
        }
        if ($request->filled('search_q')) {
            $q = $request->search_q;
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")->orWhere('address', 'like', "%{$q}%");
            });
        }

        $stations = $query->get()->map(function ($st) {
            $avg = Review::where('station_id', $st->id)->avg('rating');
            $st->avg_rating = $avg ? round($avg, 1) : 0;
            $st->available_chargers_count = $st->chargers->where('status', 'Available')->count();
            $st->latitude = $st->latitude ? (float) $st->latitude : null;
            $st->longitude = $st->longitude ? (float) $st->longitude : null;
            return $st;
        });

        if ($request->filled('type')) {
            $stations = $stations->filter(fn ($st) => $st->chargers->contains('type', $request->type))->values();
        }
        if ($request->boolean('only_available')) {
            $stations = $stations->filter(fn ($st) => $st->available_chargers_count > 0)->values();
        }

        return $this->successResponse('تم جلب قائمة المحطات مع إحداثياتها بنجاح.', $stations);
    }

    public function stationDetails($id)
    {
        $station = Station::with(['chargers.connectors'])->find($id);
        if (!$station) {
            return $this->errorResponse('المحطة غير موجودة.', 404);
        }
        $avg = Review::where('station_id', $station->id)->avg('rating');
        $station->avg_rating = $avg ? round($avg, 1) : 0;
        $station->latitude = $station->latitude ? (float) $station->latitude : null;
        $station->longitude = $station->longitude ? (float) $station->longitude : null;

        return $this->successResponse('تم جلب تفاصيل المحطة وإحداثياتها بنجاح.', $station);
    }

    public function stationChargers($stationId)
    {
        $chargers = Charger::with('connectors')->where('station_id', $stationId)->get();
        return $this->successResponse('تم جلب شواحن المحطة بنجاح.', $chargers);
    }

    public function storeStation(Request $request)
    {
        if (!$this->hasAdminPermission($request->user(), 'stations.create')) {
            return $this->errorResponse('غير مصرح لك بإضافة محطات.', 403);
        }

        $request->validate([
            'name'          => 'required|string|max:255',
            'city'          => 'required|string|max:100',
            'address'       => 'required|string|max:255',
            'latitude'      => 'nullable|numeric|between:-90,90',
            'longitude'     => 'nullable|numeric|between:-180,180',
            'description'   => 'nullable|string',
            'working_hours' => 'nullable|string|max:100',
            'facilities'    => 'nullable|string|max:1000',
            'contact_info'  => 'nullable|string|max:255',
            'status'        => 'required|in:Active,Maintenance,Inactive',
        ]);

        $station = Station::create([
            'name'          => $request->name,
            'city'          => $request->city,
            'address'       => $request->address,
            'latitude'      => $request->latitude ?? 33.5138,
            'longitude'     => $request->longitude ?? 36.2765,
            'description'   => $request->description,
            'working_hours' => $request->working_hours ?? '24/7',
            'facilities'    => $request->facilities,
            'contact_info'  => $request->contact_info,
            'status'        => $request->status,
        ]);

        return $this->successResponse('تمت إضافة المحطة بنجاح.', $station, 201);
    }

    public function updateStation(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'stations.update')) {
            return $this->errorResponse('غير مصرح لك بتعديل المحطات.', 403);
        }

        $station = Station::findOrFail($id);

        $request->validate([
            'name'          => 'sometimes|string|max:255',
            'city'          => 'sometimes|string|max:100',
            'address'       => 'sometimes|string|max:255',
            'latitude'      => 'nullable|numeric|between:-90,90',
            'longitude'     => 'nullable|numeric|between:-180,180',
            'description'   => 'nullable|string',
            'working_hours' => 'nullable|string|max:100',
            'facilities'    => 'nullable|string|max:1000',
            'contact_info'  => 'nullable|string|max:255',
            'status'        => 'sometimes|in:Active,Maintenance,Inactive',
        ]);

        $station->update($request->only([
            'name', 'city', 'address', 'latitude', 'longitude',
            'description', 'working_hours', 'facilities', 'contact_info', 'status',
        ]));

        return $this->successResponse('تم تحديث بيانات المحطة بنجاح.', $station);
    }

    public function destroyStation(Request $request, $id)
    {
        if (!$this->hasAdminPermission($request->user(), 'stations.delete')) {
            return $this->errorResponse('غير مصرح لك بحذف المحطات.', 403);
        }

        $station = Station::findOrFail($id);
        $station->delete();

        return $this->successResponse('تم حذف المحطة بنجاح.');
    }

    public function storeCharger(Request $request)
    {
        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'chargers.create')) {
            return $this->errorResponse('غير مصرح لك بإضافة شواحن.', 403);
        }

        $request->validate([
            'station_id'       => 'required|exists:stations,id',
            'code'             => 'required|string|max:100',
            'manufacturer'     => 'nullable|string|max:100',
            'model'            => 'nullable|string|max:100',
            'serial_number'    => 'nullable|string|max:100',
            'firmware_version' => 'nullable|string|max:50',
            'type'             => 'required|in:AC,DC',
            'max_power_kw'     => 'required|numeric|min:1',
            'connector_type'   => 'required|in:Type 2,CCS2,CHAdeMO',
        ]);

        if (!$this->canManageStation($user, $request->station_id)) {
            return $this->errorResponse('عذراً، يمكنك إضافة شواحن في محطتك المخصصة فقط.', 403);
        }

        $charger = Charger::create([
            'station_id'       => $request->station_id,
            'code'             => $request->code,
            'manufacturer'     => $request->manufacturer,
            'model'            => $request->model,
            'serial_number'    => $request->serial_number,
            'firmware_version' => $request->firmware_version,
            'type'             => $request->type,
            'max_power_kw'     => $request->max_power_kw,
            'status'           => 'Available',
        ]);

        Connector::create([
            'charger_id'       => $charger->id,
            'connector_number' => 1,
            'connector_type'   => $request->connector_type,
            'power_type'       => $request->type,
            'max_power_kw'     => $request->max_power_kw,
            'status'           => 'Available',
        ]);

        return $this->successResponse('تمت إضافة الشاحن والمقبس بنجاح.', $charger->load('connectors'), 201);
    }

    public function updateChargerStatus(Request $request, $chargerId)
    {
        $user = $request->user();
        if (!$this->isManagerOrAdmin($user) && !$this->hasAdminPermission($user, 'chargers.update')) {
            return $this->errorResponse('غير مصرح لك.', 403);
        }

        $request->validate(['status' => 'required|in:Available,OutOfService,Maintenance']);
        $charger = Charger::findOrFail($chargerId);

        if (!$this->canManageStation($user, $charger->station_id)) {
            return $this->errorResponse('عذراً، لا تملك صلاحية تغيير حالة شاحن في محطة أخرى.', 403);
        }

        $charger->update(['status' => $request->status]);

        $cancelledCount = 0;
        if (in_array($request->status, ['Maintenance', 'OutOfService'])) {
            $cancelledCount = app(ChargingAutomationService::class)->cancelReservationsForUnavailableCharger($charger);
        }

        $msg = "تم تحديث حالة الشاحن {$charger->code} إلى {$request->status}.";
        if ($cancelledCount > 0) {
            $msg .= " وتم إلغاء ({$cancelledCount}) حجز مؤكد تلقائياً (ChargerUnavailable) وإشعار السائقين.";
        }

        return $this->successResponse($msg, [
            'charger'                => $charger,
            'cancelled_reservations' => $cancelledCount,
        ]);
    }
}
