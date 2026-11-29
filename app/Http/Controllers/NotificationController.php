<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\DeviceToken;
use App\Models\SystemNotification;

class NotificationController extends Controller
{
    // حفظ توكن جهاز المستخدم
    public function storeToken(Request $request)
    {
        $request->validate([
            'token' => 'required|string',
            'device_type' => 'nullable|string'
        ]);

        DeviceToken::updateOrCreate(
            ['user_id' => $request->user()->id, 'token' => $request->token],
            ['device_type' => $request->device_type]
        );

        return response()->json([
            'success' => true,
            'message' => 'تم حفظ التوكن بنجاح'
        ]);
    }

    // عرض إشعارات المستخدم الحالي
    public function index(Request $request)
    {
        $notifications = SystemNotification::where('user_id', $request->user()->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $notifications
        ]);
    }
}
