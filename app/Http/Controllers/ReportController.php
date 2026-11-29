<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Report;

class ReportController extends Controller
{
    // 1. المستخدم يرسل بلاغ جديد
    public function store(Request $request)
    {
        $request->validate([
            'message' => 'required|string|max:1000'
        ]);

        $report = Report::create([
            'user_id' => auth()->id(),
            'message' => $request->message,
            'status' => 'pending'
        ]);

        return response()->json([
            'success' => true,
            'message' => 'تم إرسال البلاغ بنجاح، سيتم الرد عليك قريباً',
            'data' => $report
        ], 201);
    }

    // 2. المستخدم يعرض بلاغاته الخاصة وحالة الردود عليها
    public function myReports()
    {
        $reports = Report::where('user_id', auth()->id())
                         ->orderBy('created_at', 'desc')
                         ->get();

        return response()->json(['success' => true, 'data' => $reports]);
    }

    // 3. الإدارة تعرض جميع البلاغات (يُفضل لاحقاً حمايتها بصلاحيات المدير)
    public function index()
    {
        $reports = Report::with('user:id,full_name,email,phone')
                         ->orderBy('created_at', 'desc')
                         ->get();

        return response()->json(['success' => true, 'data' => $reports]);
    }

    // 4. الإدارة ترد على البلاغ
    public function reply(Request $request, $id)
    {
        $request->validate([
            'admin_reply' => 'required|string'
        ]);

        $report = Report::findOrFail($id);

        $report->update([
            'admin_reply' => $request->admin_reply,
            'status' => 'replied'
        ]);

        // ملاحظة: يمكنك مستقبلاً استدعاء FCMService هنا لإرسال إشعار للمستخدم بأن الإدارة ردت عليه

        return response()->json([
            'success' => true,
            'message' => 'تم الرد على البلاغ بنجاح',
            'data' => $report
        ]);
    }
}
