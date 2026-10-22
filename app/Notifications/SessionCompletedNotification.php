<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;

class SessionCompletedNotification extends Notification
{
    use Queueable;

    protected $session;

    // تمرير بيانات الجلسة للإشعار عند استدعائه
    public function __construct($session)
    {
        $this->session = $session;
    }

    /**
     * تحديد قنوات الإرسال (هنا سنستخدم قاعدة البيانات كقناة افتراضية)
     */
    public function via($notifiable)
    {
        return ['database'];
        // في المشاريع الحقيقية، نستخدم قنوات مخصصة لـ FCM أو حزم مثل kreait/laravel-firebase
    }

    /**
     * شكل البيانات التي سيتم حفظها في جدول الإشعارات في قاعدة البيانات
     */
    public function toDatabase($notifiable)
    {
        return [
            'session_id' => $this->session->id,
            'title' => 'اكتمل شحن سيارتك!',
            'message' => 'يرجى تحريك سيارتك من المحطة لبدء فترة السماح وتجنب رسوم التأخير (Overstay Fees).',
            'final_soc' => $this->session->current_soc,
        ];
    }

    /**
     * دالة مساعدة لمحاكاة إرسال الإشعار الفعلي إلى سيرفرات Firebase
     */
    public function sendFcmNotification($deviceToken)
    {
        if (!$deviceToken) return;

        // هذا كود توضيحي لكيفية إرسال الطلب إلى Firebase (يحتاج إلى Server Key من حسابك في فايربيس)
        /*
        Http::withHeaders([
            'Authorization' => 'key=YOUR_FCM_SERVER_KEY',
            'Content-Type' => 'application/json',
        ])->post('https://fcm.googleapis.com/fcm/send', [
            'to' => $deviceToken,
            'notification' => [
                'title' => 'اكتمل الشحن!',
                'body' => 'يرجى تحريك سيارتك لتجنب رسوم التأخير.',
            ],
            'data' => [
                'session_id' => $this->session->id
            ]
        ]);
        */
    }
}
