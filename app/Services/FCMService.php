<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;

class FCMService
{
    /**
     * إرسال إشعار موحد: (قاعدة بيانات الويب + إشعار هاتف FCM + بريد إلكتروني مجتاز لفلاتر Spam)
     */
    public static function sendAndSave(int $userId, string $title, string $body, string $type = 'General', bool $sendEmail = true): Notification
    {
        // 1. حفظ الإشعار في جدول notifications ليظهر في واجهة الويب وتطبيق الموبايل
        $notification = Notification::create([
            'user_id' => $userId,
            'title'   => $title,
            'body'    => $body,
            'type'    => $type,
            'is_read' => false,
        ]);

        $user = User::find($userId);
        if (!$user) {
            return $notification;
        }

        // 2. إرسال إشعار الهاتف المحمول (Push Notification) عبر جدول device_tokens
        try {
            $tokens = DB::table('device_tokens')
                ->where('user_id', $userId)
                ->pluck('token')
                ->toArray();

            $serverKey = config('services.fcm.server_key');
            if (!empty($tokens) && !empty($serverKey)) {
                Http::withHeaders([
                    'Authorization' => 'key=' . $serverKey,
                    'Content-Type'  => 'application/json',
                ])->post('https://fcm.googleapis.com/fcm/send', [
                    'registration_ids' => $tokens,
                    'notification' => [
                        'title' => $title,
                        'body'  => $body,
                        'sound' => 'default',
                    ],
                    'data' => [
                        'type'            => $type,
                        'notification_id' => $notification->id,
                    ],
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('FCM Push Error: ' . $e->getMessage());
        }

        // 3. إرسال بريد إلكتروني (Email) للمستخدم مجتاز لفلاتر الـ Spam ليدخل للـ Primary مباشرة
        if ($sendEmail && !empty($user->email)) {
            try {
                $badgeColor = match ($type) {
                    'Emergency', 'AdminAlert' => '#e11d48',
                    'SessionStarted'          => '#0284c7',
                    'SessionCompleted'        => '#10b981',
                    default                   => '#10b981',
                };

                $cleanSubject = trim(preg_replace('/[\x{1F000}-\x{1FFFF}|\x{2600}-\x{27BF}]/u', '', $title));

                $targetEmail = str_ends_with(strtolower(trim($user->email)), '@ecar.com')
                    ? config('mail.from.address', 'ecarsy2030@gmail.com')
                    : $user->email;

                $htmlContent = "<!DOCTYPE html>
                <html lang='ar' dir='rtl'>
                <head><meta charset='UTF-8'></head>
                <body style='margin:0; padding:20px; background-color:#f8fafc; font-family:Tahoma, Arial, sans-serif;'>
                    <div dir='rtl' style='background:#0f172a; color:#f8fafc; padding:24px; border-radius:16px; max-width:520px; margin:auto; border:1px solid #1e293b;'>
                        <div style='border-bottom:1px solid #1e293b; padding-bottom:12px; margin-bottom:16px;'>
                            <span style='background:{$badgeColor}; color:#ffffff; padding:4px 10px; border-radius:8px; font-weight:bold; font-size:12px;'>منصة ECar Syria</span>
                            <h2 style='color:#ffffff; margin:12px 0 4px 0; font-size:18px;'>{$title}</h2>
                        </div>
                        <p style='color:#cbd5e1; font-size:14px; line-height:1.7;'>مرحباً <b>{$user->full_name}</b> ({$user->email})،</p>
                        <div style='background:#020617; border-right:4px solid {$badgeColor}; padding:14px; border-radius:8px; color:#e2e8f0; font-size:14px; line-height:1.7;'>
                            {$body}
                        </div>
                        <p style='color:#64748b; font-size:11px; margin-top:20px; text-align:center;'>
                            إشعار رسمي من نظام إدارة محطات الشحن ECar - التوقيت: " . now()->format('Y-m-d H:i') . "
                        </p>
                    </div>
                </body>
                </html>";

                Mail::html($htmlContent, function ($message) use ($user, $targetEmail, $cleanSubject) {
                    $message->to($targetEmail, $user->full_name)
                            ->replyTo(config('mail.from.address'), config('mail.from.name'))
                            ->subject("منصة ECar - {$cleanSubject}");
                });
            } catch (\Throwable $e) {
                Log::warning('Email Send Error: ' . $e->getMessage());
            }
        }

        return $notification;
    }
}
