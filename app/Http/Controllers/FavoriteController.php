<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Favorite;

class FavoriteController extends Controller
{
    // عرض قائمة المحطات المفضلة للمستخدم
    public function index()
    {
        $favorites = Favorite::with('station')->where('user_id', auth()->id())->get();

        return response()->json([
            'success' => true,
            'data' => $favorites
        ]);
    }

    // إضافة محطة للمفضلة أو إزالتها إذا كانت موجودة (Toggle)
    public function toggle(Request $request)
    {
        $request->validate([
            'station_id' => 'required|exists:stations,id'
        ]);

        $favorite = Favorite::where('user_id', auth()->id())
                            ->where('station_id', $request->station_id)
                            ->first();

        if ($favorite) {
            $favorite->delete();
            return response()->json(['success' => true, 'message' => 'تم إزالة المحطة من المفضلة']);
        }

        $newFavorite = Favorite::create([
            'user_id' => auth()->id(),
            'station_id' => $request->station_id
        ]);

        return response()->json([
            'success' => true,
            'message' => 'تم إضافة المحطة إلى المفضلة',
            'data' => $newFavorite
        ]);
    }
}
