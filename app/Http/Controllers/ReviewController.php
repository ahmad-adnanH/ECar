<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Review;
use App\Models\ChargingSession;

class ReviewController extends Controller
{
    public function index($stationId)
    {
        $reviews = Review::with('user:id,full_name')->where('station_id', $stationId)->get();
        $average = $reviews->avg('rating');

        return response()->json([
            'success' => true,
            'data' => [
                'average_rating' => round($average ?? 0, 1),
                'total_reviews'  => $reviews->count(),
                'reviews'        => $reviews
            ]
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'station_id' => 'required|exists:stations,id',
            'rating'     => 'required|integer|min:1|max:5',
            'comment'    => 'nullable|string|max:500'
        ]);

        // القاعدة BR-012: التحقق من وجود جلسة شحن مكتملة للمستخدم في هذه المحطة
        $hasCompletedSession = ChargingSession::where('charging_status', 'Completed')
            ->whereHas('reservation', function ($query) use ($request) {
                $query->where('user_id', auth()->id())
                      ->where('station_id', $request->station_id);
            })->exists();

        if (!$hasCompletedSession) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكنك تقييم هذه المحطة قبل إتمام جلسة شحن واحدة على الأقل فيها.'
            ], 403);
        }

        $review = Review::updateOrCreate(
            ['user_id' => auth()->id(), 'station_id' => $request->station_id],
            ['rating' => $request->rating, 'comment' => $request->comment]
        );

        return response()->json([
            'success' => true,
            'message' => 'تم حفظ التقييم بنجاح',
            'data'    => $review
        ]);
    }

    public function destroy($stationId)
    {
        $review = Review::where('user_id', auth()->id())
            ->where('station_id', $stationId)
            ->first();

        if (!$review) {
            return response()->json(['success' => false, 'message' => 'التقييم غير موجود'], 404);
        }

        $review->delete();

        return response()->json(['success' => true, 'message' => 'تم حذف التقييم بنجاح']);
    }
}
