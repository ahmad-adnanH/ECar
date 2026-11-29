<?php

namespace App\Services;

use App\Models\Charger;
use App\Models\ChargingSession;
use App\Models\Reservation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ChargingAutomationService
{
    /**
     * جلب إعدادات التسعير الحالية من قاعدة البيانات
     */
    public function getPricingSettings(): object
    {
        if (Schema::hasTable('pricing')) {
            $row = DB::table('pricing')->first();
            if ($row) {
                return $row;
            }
        }

        return (object) [
            'ac_price_syp'     => 2500,
            'dc_price_syp'     => 4000,
            'overstay_fee_syp' => 5000,
        ];
    }

    /**
     * السعر المناسب لنوع الشاحن (AC أو DC)
     */
    public function getUnitPriceForCharger(Charger $charger): float
    {
        $pricing = $this->getPricingSettings();
        return (float) ($charger->type === 'AC' ? $pricing->ac_price_syp : $pricing->dc_price_syp);
    }

    /**
     * تحرير الشاحن بذكاء مع مراعاة عدم وجود جلسة نشطة أو حجوزات مؤكدة أخرى
     */
    public function releaseChargerIfNoOtherBookings(int $chargerId): void
    {
        $charger = Charger::find($chargerId);
        if (!$charger || in_array($charger->status, ['Maintenance', 'OutOfService', 'Out of Service'])) {
            return;
        }

        $hasActiveSession = ChargingSession::where('charging_status', 'InProgress')
            ->whereHas('reservation', fn ($q) => $q->where('charger_id', $chargerId))
            ->exists();

        if ($hasActiveSession) {
            return;
        }

        $hasOtherConfirmed = Reservation::where('charger_id', $chargerId)
            ->where('status', 'Confirmed')
            ->exists();

        $charger->update(['status' => $hasOtherConfirmed ? 'Reserved' : 'Available']);
    }

    /**
     * 1. تحديث محاكاة جميع جلسات الشحن الجارية تلقائياً حسب الزمن الفعلي
     */
    public function syncRealTimeSessions(): int
    {
        $activeSessions = ChargingSession::with(['reservation.vehicle', 'reservation.charger'])
            ->where('charging_status', 'InProgress')
            ->get();

        $syncedCount = 0;

        foreach ($activeSessions as $session) {
            if (!$session->reservation || !$session->reservation->vehicle || !$session->reservation->charger) {
                continue;
            }

            $vehicle = $session->reservation->vehicle;
            $charger = $session->reservation->charger;

            $startTime = Carbon::parse($session->actual_start_time);
            $elapsedSeconds = max(0, $startTime->diffInSeconds(Carbon::now(), false));
            $elapsedHours = $elapsedSeconds / 3600;

            $initialSoc = (float) $session->reservation->current_soc_at_booking;
            $targetSoc  = (float) $session->target_soc;
            $socDiff    = max(0, $targetSoc - $initialSoc);
            $maxRequiredEnergy = ($vehicle->battery_capacity * $socDiff) / 100;

            $rawEnergy = $session->actual_power_kw * $elapsedHours;
            $energyAdded = min($rawEnergy, $maxRequiredEnergy);

            $socIncrease = ($energyAdded / max($vehicle->battery_capacity, 1)) * 100;
            $newSoc = min($initialSoc + $socIncrease, $targetSoc);

            // استخدام السعر المثبّت وقت بدء الجلسة (FR-075) مع قيمة احتياطية للجلسات القديمة
            $pricePerKwhSyp = $session->price_per_kwh !== null
                ? (float) $session->price_per_kwh
                : $this->getUnitPriceForCharger($charger);

            $currentCostSyp = round($energyAdded * $pricePerKwhSyp, 0);
            $wasBelowTarget = (float) $session->current_soc < $targetSoc;

            $session->update([
                'current_soc'          => round($newSoc, 2),
                'energy_delivered_kwh' => round($energyAdded, 2),
                'final_cost'           => $currentCostSyp,
            ]);

            $syncedCount++;

            // تنبيه لمرة واحدة عند الوصول إلى Target SOC (لا يوجد Auto-Stop؛ الإيقاف بيد المدير)
            if ($wasBelowTarget && $newSoc >= $targetSoc) {
                FCMService::sendAndSave(
                    $session->reservation->user_id,
                    '🔋 وصلت البطارية إلى النسبة المطلوبة',
                    "وصل شحن سيارتك إلى ({$session->target_soc}%) بتكلفة طاقة (" . number_format($currentCostSyp) . " ل.س). بانتظار إيقاف الشحن من قبل مدير المحطة.",
                    'TargetReached',
                    true
                );

                $stationId = $session->reservation->station_id;
                $managers = User::where('is_admin', 2)
                    ->orWhere(function ($q) use ($stationId) {
                        $q->where('is_admin', 1)->where('station_id', $stationId);
                    })->pluck('id');

                foreach ($managers as $managerId) {
                    FCMService::sendAndSave(
                        (int) $managerId,
                        '🔔 مركبة وصلت إلى Target SOC وتحتاج إيقاف الشحن',
                        "الجلسة رقم #{$session->id} على الشاحن ({$charger->code}) وصلت إلى نسبة {$session->target_soc}%. يرجى إيقاف الشحن يدوياً لبدء فترة السماح.",
                        'TargetReached',
                        false
                    );
                }
            }
        }

        return $syncedCount;
    }

    /**
     * 2. تحويل الحجوزات التي تجاوزت مهلة الوصول (10 دقائق) بدون حضور إلى NoShow تلقائياً (FR-058)
     */
    public function processExpiredReservations(): int
    {
        $now = Carbon::now();

        $confirmedReservations = Reservation::with(['user', 'station', 'charger'])
            ->where('status', 'Confirmed')
            ->whereDoesntHave('session')
            ->whereDate('date', '<=', $now->toDateString())
            ->get();

        $markedCount = 0;

        foreach ($confirmedReservations as $reservation) {
            $deadline = Carbon::parse($reservation->date . ' ' . $reservation->start_time)->addMinutes(10);

            if ($now->greaterThan($deadline)) {
                $reservation->update([
                    'status'              => 'NoShow',
                    'cancelled_by'        => 'System',
                    'cancellation_reason' => 'NoShow',
                    'cancelled_at'        => $now,
                ]);

                if ($reservation->user) {
                    $reservation->user->increment('no_show_count');
                }

                $this->releaseChargerIfNoOtherBookings((int) $reservation->charger_id);

                FCMService::sendAndSave(
                    $reservation->user_id,
                    '⚠️ انتهاء مهلة الوصول وتسجيل عدم حضور (No-Show)',
                    "انتهت مهلة الوصول (10 دقائق) لحجزك رقم #{$reservation->id} في محطة (" . ($reservation->station->name ?? '-') . ") دون بدء الشحن، وتم تحويل الحجز تلقائياً إلى NoShow وتحرير الشاحن.",
                    'ReservationCancelled',
                    true
                );

                $markedCount++;
            }
        }

        return $markedCount;
    }

    /**
     * 3. إرسال تذكير قبل موعد الحجز بـ 30 دقيقة (ReservationReminder - FR-110)
     */
    public function sendUpcomingReminders(): int
    {
        $now = Carbon::now();
        $windowEnd = $now->copy()->addMinutes(30);

        $upcoming = Reservation::with(['station', 'charger'])
            ->where('status', 'Confirmed')
            ->whereNull('reminder_sent_at')
            ->whereDoesntHave('session')
            ->whereDate('date', '>=', $now->toDateString())
            ->whereDate('date', '<=', $windowEnd->toDateString())
            ->get();

        $sentCount = 0;

        foreach ($upcoming as $reservation) {
            $startDateTime = Carbon::parse($reservation->date . ' ' . $reservation->start_time);

            if ($startDateTime->greaterThan($now) && $startDateTime->lessThanOrEqualTo($windowEnd)) {
                $minutesLeft = max(1, (int) $now->diffInMinutes($startDateTime));

                FCMService::sendAndSave(
                    $reservation->user_id,
                    '⏰ تذكير بقرب موعد حجز الشحن',
                    "يتبقى حوالي {$minutesLeft} دقيقة على موعد حجزك رقم #{$reservation->id} في محطة (" . ($reservation->station->name ?? '-') . ") على الشاحن (" . ($reservation->charger->code ?? '-') . ") الساعة {$startDateTime->format('H:i')}. يرجى الحضور قبل انتهاء مهلة الـ 10 دقائق.",
                    'ReservationReminder',
                    true
                );

                $reservation->update(['reminder_sent_at' => $now]);
                $sentCount++;
            }
        }

        return $sentCount;
    }

    /**
     * 4. إلغاء الحجوزات المؤكدة تلقائياً عند تعطل الشاحن أو وضعه بالصيانة دون معاقبة السائق (ChargerUnavailable)
     */
    public function cancelReservationsForUnavailableCharger(Charger $charger): int
    {
        $affectedReservations = Reservation::with('station')
            ->where('charger_id', $charger->id)
            ->where('status', 'Confirmed')
            ->whereDoesntHave('session')
            ->get();

        $cancelledCount = 0;

        foreach ($affectedReservations as $reservation) {
            $reservation->update([
                'status'              => 'Cancelled',
                'cancelled_by'        => 'System',
                'cancellation_reason' => 'ChargerUnavailable',
                'cancelled_at'        => Carbon::now(),
            ]);

            FCMService::sendAndSave(
                $reservation->user_id,
                '🔧 تم إلغاء الحجز بسبب تعطل الشاحن',
                "نعتذر، تم إلغاء حجزك رقم #{$reservation->id} على الشاحن ({$charger->code}) في محطة (" . ($reservation->station->name ?? '-') . ") لأن الشاحن أصبح خارج الخدمة/قيد الصيانة (ChargerUnavailable). لم يُحتسب أي غياب على حسابك، ويمكنك اختيار شاحن أو موعد آخر.",
                'ReservationCancelled',
                true
            );

            $cancelledCount++;
        }

        return $cancelledCount;
    }

    /**
     * تشغيل جميع مهام الأتمتة الدورية دفعة واحدة
     */
    public function runAll(): array
    {
        return [
            'sessions_synced' => $this->syncRealTimeSessions(),
            'no_shows'        => $this->processExpiredReservations(),
            'reminders'       => $this->sendUpcomingReminders(),
        ];
    }
}
