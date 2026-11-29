<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChargingSession;
use App\Models\Payment;
use App\Models\Report;
use App\Models\Review;
use App\Models\Station;
use App\Models\Vehicle;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\ChargingAutomationService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class EvUserDetailsApiController extends Controller
{
    private function successResponse(string $message, $data = [], int $status = 200)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ], $status);
    }

    private function errorResponse(string $message, int $status = 400, $errors = [])
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors'  => $errors,
        ], $status);
    }

    /**
     * حساب المسافة بالكيلومتر باستخدام معادلة Haversine (FR-032)
     */
    private function haversineDistanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * (sin($dLng / 2) ** 2);

        return round($earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a)), 2);
    }

    /**
     * عرض المحطات مع البحث والفلترة والترتيب والمسافة وروابط Google Maps (FR-028 -> FR-046 & NFR-007)
     */
    public function stations(Request $request)
    {
        $pricing = app(ChargingAutomationService::class)->getPricingSettings();
        $query = Station::with(['chargers.connectors']);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        } else {
            $query->where('status', 'Active');
        }

        if ($request->filled('city')) {
            $query->where('city', $request->city);
        }

        if ($request->filled('search_q')) {
            $q = trim((string) $request->search_q);
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")
                    ->orWhere('address', 'like', "%{$q}%")
                    ->orWhere('city', 'like', "%{$q}%");
            });
        }

        $ratingsMap = Review::selectRaw('station_id, ROUND(AVG(rating), 1) as avg_rating, COUNT(*) as reviews_count')
            ->groupBy('station_id')
            ->get()
            ->keyBy('station_id');

        $userLat = $request->filled('user_lat') ? (float) $request->user_lat : null;
        $userLng = $request->filled('user_lng') ? (float) $request->user_lng : null;

        $stations = $query->get()->map(function ($st) use ($ratingsMap, $pricing, $userLat, $userLng) {
            $ratingObj = $ratingsMap[$st->id] ?? null;
            $st->avg_rating = $ratingObj ? (float) $ratingObj->avg_rating : 0.0;
            $st->reviews_count = $ratingObj ? (int) $ratingObj->reviews_count : 0;
            $st->available_chargers_count = $st->chargers->where('status', 'Available')->count();
            $st->max_power_kw = (float) ($st->chargers->max('max_power_kw') ?? 0);
            $st->latitude = $st->latitude !== null ? (float) $st->latitude : null;
            $st->longitude = $st->longitude !== null ? (float) $st->longitude : null;

            $hasAc = $st->chargers->contains('type', 'AC');
            $hasDc = $st->chargers->contains('type', 'DC');
            $minPrice = $hasAc ? (float) $pricing->ac_price_syp : ($hasDc ? (float) $pricing->dc_price_syp : (float) $pricing->ac_price_syp);

            $st->starting_price_syp = $minPrice;
            $st->pricing = [
                'ac_price_syp'     => (float) $pricing->ac_price_syp,
                'dc_price_syp'     => (float) $pricing->dc_price_syp,
                'overstay_fee_syp' => (float) $pricing->overstay_fee_syp,
            ];
            $st->google_maps_url = ($st->latitude && $st->longitude)
                ? "https://www.google.com/maps/search/?api=1&query={$st->latitude},{$st->longitude}"
                : null;
            $st->distance_km = ($userLat !== null && $userLng !== null && $st->latitude && $st->longitude)
                ? $this->haversineDistanceKm($userLat, $userLng, $st->latitude, $st->longitude)
                : null;

            return $st;
        });

        // فلاتر إضافية (FR-045)
        if ($request->filled('type')) {
            $stations = $stations->filter(fn ($st) => $st->chargers->contains('type', $request->type));
        }

        if ($request->filled('connector_type')) {
            $connType = $request->connector_type;
            $stations = $stations->filter(fn ($st) => $st->chargers->contains(
                fn ($ch) => $ch->connectors->contains('connector_type', $connType)
            ));
        }

        if ($request->filled('min_power')) {
            $minPower = (float) $request->min_power;
            $stations = $stations->filter(fn ($st) => $st->max_power_kw >= $minPower);
        }

        if ($request->filled('max_price')) {
            $maxPrice = (float) $request->max_price;
            $stations = $stations->filter(fn ($st) => $st->starting_price_syp <= $maxPrice);
        }

        if ($request->boolean('only_available')) {
            $stations = $stations->filter(fn ($st) => $st->available_chargers_count > 0);
        }

        // الترتيب (FR-046): distance | price | availability | rating
        $sortBy = $request->input('sort_by');
        $stations = match ($sortBy) {
            'distance'     => $stations->sortBy(fn ($st) => $st->distance_km ?? 999999),
            'price'        => $stations->sortBy('starting_price_syp'),
            'availability' => $stations->sortByDesc('available_chargers_count'),
            'rating'       => $stations->sortByDesc('avg_rating'),
            default        => $stations,
        };

        $stations = $stations->values();

        // Pagination اختيارية أو افتراضية عند تمرير per_page (NFR-007)
        if ($request->filled('per_page') || $request->filled('page')) {
            $perPage = max(1, min(100, (int) $request->input('per_page', 15)));
            $page = max(1, (int) $request->input('page', 1));
            $paginator = new LengthAwarePaginator(
                $stations->forPage($page, $perPage)->values(),
                $stations->count(),
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->query()]
            );

            return $this->successResponse('تم جلب قائمة المحطات بنجاح.', $paginator);
        }

        return $this->successResponse('تم جلب قائمة المحطات مع إحداثياتها بنجاح.', $stations);
    }

    public function stationDetails($id)
    {
        $station = Station::with(['chargers.connectors'])->find($id);
        if (!$station) {
            return $this->errorResponse('المحطة غير موجودة.', 404);
        }

        $pricing = app(ChargingAutomationService::class)->getPricingSettings();
        $avg = Review::where('station_id', $station->id)->avg('rating');
        $station->avg_rating = $avg ? round($avg, 1) : 0;
        $station->reviews_count = Review::where('station_id', $station->id)->count();
        $station->latitude = $station->latitude !== null ? (float) $station->latitude : null;
        $station->longitude = $station->longitude !== null ? (float) $station->longitude : null;
        $station->pricing = $pricing;
        $station->google_maps_url = ($station->latitude && $station->longitude)
            ? "https://www.google.com/maps/search/?api=1&query={$station->latitude},{$station->longitude}"
            : null;

        return $this->successResponse('تم جلب تفاصيل المحطة وإحداثياتها بنجاح.', $station);
    }

    public function showVehicle(Request $request, $id)
    {
        $vehicle = Vehicle::where('user_id', $request->user()->id)->find($id);
        if (!$vehicle) {
            return $this->errorResponse('المركبة غير موجودة.', 404);
        }

        return $this->successResponse('تم جلب بيانات المركبة بنجاح.', $vehicle);
    }

    public function showSession(Request $request, $id)
    {
        app(ChargingAutomationService::class)->syncRealTimeSessions();

        $session = ChargingSession::with(['reservation.station', 'reservation.charger', 'reservation.vehicle', 'payment'])
            ->whereHas('reservation', fn ($q) => $q->where('user_id', $request->user()->id))
            ->find($id);

        if (!$session) {
            return $this->errorResponse('جلسة الشحن غير موجودة.', 404);
        }

        return $this->successResponse('تم جلب تفاصيل جلسة الشحن بنجاح.', $session);
    }

    public function showPayment(Request $request, $id)
    {
        $payment = Payment::with(['session.reservation.station', 'session.reservation.charger'])
            ->where('user_id', $request->user()->id)
            ->find($id);

        if (!$payment) {
            return $this->errorResponse('عملية الدفع غير موجودة.', 404);
        }

        return $this->successResponse('تم جلب تفاصيل عملية الدفع بنجاح.', $payment);
    }

    public function walletTransactions(Request $request)
    {
        $wallet = Wallet::firstOrCreate(['user_id' => $request->user()->id], ['balance' => 0]);
        $perPage = max(1, min(100, (int) $request->input('per_page', 15)));

        $transactions = WalletTransaction::where('wallet_id', $wallet->id)
            ->latest()
            ->paginate($perPage);

        return $this->successResponse('تم جلب سجل حركات المحفظة بنجاح.', $transactions);
    }

    public function showTicket(Request $request, $id)
    {
        $ticket = Report::with(['station:id,name', 'assignee:id,full_name'])
            ->where('user_id', $request->user()->id)
            ->find($id);

        if (!$ticket) {
            return $this->errorResponse('تذكرة الدعم غير موجودة.', 404);
        }

        return $this->successResponse('تم جلب تفاصيل تذكرة الدعم بنجاح.', $ticket);
    }
}
