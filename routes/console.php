<?php

use App\Services\ChargingAutomationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('ecar:run-automation', function (ChargingAutomationService $automation) {
    $result = $automation->runAll();

    $this->info(
        "ECar Automation Completed -> " .
        "Sessions Synced: {$result['sessions_synced']} | " .
        "Auto No-Shows: {$result['no_shows']} | " .
        "Reminders Sent: {$result['reminders']}"
    );
})->purpose('تشغيل محاكاة الشحن، فحص حالات عدم الحضور (NoShow)، وإرسال تذكيرات الحجوزات');

Schedule::command('ecar:run-automation')
    ->everyMinute()
    ->withoutOverlapping();
