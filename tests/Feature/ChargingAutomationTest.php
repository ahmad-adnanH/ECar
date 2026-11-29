<?php

namespace Tests\Feature;

use App\Models\Charger;
use App\Models\Connector;
use App\Models\Notification;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ChargingAutomationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Http::fake();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->seed(DatabaseSeeder::class);
    }

    public function test_automation_command_marks_expired_reservations_as_noshow_and_sends_reminders(): void
    {
        $driver  = User::where('email', 'driver@ecar.com')->firstOrFail();
        $site1   = Station::where('name', 'محطة الشام المركزية - المزة')->firstOrFail();
        $vehicle = Vehicle::where('user_id', $driver->id)->where('model', 'Model 3')->firstOrFail();

        $charger1 = Charger::where('station_id', $site1->id)->where('code', 'AC-07-T2')->firstOrFail();
        $conn1    = Connector::where('charger_id', $charger1->id)->firstOrFail();

        $charger2 = Charger::where('station_id', $site1->id)->where('code', 'AC-11-T2')->firstOrFail();
        $conn2    = Connector::where('charger_id', $charger2->id)->firstOrFail();

        // 1. حجز مضى على وقت بدايته 25 دقيقة (تجاوز مهلة الـ 10 دقائق)
        $past = now()->subMinutes(25);
        $expiredRes = Reservation::create([
            'user_id'                => $driver->id,
            'vehicle_id'             => $vehicle->id,
            'station_id'             => $site1->id,
            'charger_id'             => $charger1->id,
            'connector_id'           => $conn1->id,
            'date'                   => $past->toDateString(),
            'start_time'             => $past->format('H:i:s'),
            'arrival_deadline'       => $past->copy()->addMinutes(10)->format('H:i:s'),
            'current_soc_at_booking' => 20,
            'target_soc'             => 80,
            'energy_required_kwh'    => 45,
            'estimated_duration_min' => 60,
            'estimated_end_time'     => $past->copy()->addMinutes(60)->format('H:i:s'),
            'status'                 => 'Confirmed',
        ]);
        $charger1->update(['status' => 'Reserved']);

        // 2. حجز قادم بعد 15 دقيقة (يستحق إشعار تذكير ReservationReminder)
        $upcoming = now()->addMinutes(15);
        $upcomingRes = Reservation::create([
            'user_id'                => $driver->id,
            'vehicle_id'             => $vehicle->id,
            'station_id'             => $site1->id,
            'charger_id'             => $charger2->id,
            'connector_id'           => $conn2->id,
            'date'                   => $upcoming->toDateString(),
            'start_time'             => $upcoming->format('H:i:s'),
            'arrival_deadline'       => $upcoming->copy()->addMinutes(10)->format('H:i:s'),
            'current_soc_at_booking' => 30,
            'target_soc'             => 70,
            'energy_required_kwh'    => 30,
            'estimated_duration_min' => 45,
            'estimated_end_time'     => $upcoming->copy()->addMinutes(45)->format('H:i:s'),
            'status'                 => 'Confirmed',
        ]);

        // تشغيل أمر الأتمتة المجدول
        $this->artisan('ecar:run-automation')->assertSuccessful();

        // التحقق من تحويل الحجز المنتهي إلى NoShow وتحرير الشاحن
        $expiredRes->refresh();
        $this->assertEquals('NoShow', $expiredRes->status);
        $this->assertEquals('System', $expiredRes->cancelled_by);
        $this->assertEquals('Available', $charger1->fresh()->status);
        $this->assertEquals(1, $driver->fresh()->no_show_count);

        // التحقق من إرسال إشعار التذكير للحجز القادم
        $upcomingRes->refresh();
        $this->assertNotNull($upcomingRes->reminder_sent_at);
        $this->assertTrue(
            Notification::where('user_id', $driver->id)->where('type', 'ReservationReminder')->exists()
        );
    }

    public function test_three_consecutive_noshows_block_booking_until_admin_resets(): void
    {
        $driver   = User::where('email', 'driver@ecar.com')->firstOrFail();
        $manager1 = User::where('email', 'manager1@ecar.com')->firstOrFail();
        $site1    = Station::where('name', 'محطة الشام المركزية - المزة')->firstOrFail();
        $vehicle  = Vehicle::where('user_id', $driver->id)->where('model', 'Model 3')->firstOrFail();
        $charger  = Charger::where('station_id', $site1->id)->where('code', 'DC-50-CCS')->firstOrFail();
        $conn     = Connector::where('charger_id', $charger->id)->firstOrFail();

        for ($i = 1; $i <= 3; $i++) {
            Reservation::create([
                'user_id'                => $driver->id,
                'vehicle_id'             => $vehicle->id,
                'station_id'             => $site1->id,
                'charger_id'             => $charger->id,
                'connector_id'           => $conn->id,
                'date'                   => now()->subDays($i)->toDateString(),
                'start_time'             => '10:00:00',
                'arrival_deadline'       => '10:10:00',
                'current_soc_at_booking' => 20,
                'target_soc'             => 80,
                'energy_required_kwh'    => 45,
                'estimated_duration_min' => 54,
                'estimated_end_time'     => '10:54:00',
                'status'                 => 'NoShow',
                'cancelled_by'           => 'System',
                'cancellation_reason'    => 'NoShow',
            ]);
        }

        // السائق محظور من إنشاء حجز جديد
        Passport::actingAs($driver);
        $this->postJson('/api/v1/reservations', [
            'vehicle_id'  => $vehicle->id,
            'charger_id'  => $charger->id,
            'current_soc' => 20,
            'target_soc'  => 80,
            'date'        => now()->addDay()->toDateString(),
            'start_time'  => '11:00',
        ])->assertStatus(403);

        // مدير المحطة يعيد تفعيل الحساب وتصفير العداد
        Passport::actingAs($manager1);
        $this->postJson("/api/v1/admin/users/{$driver->id}/reset-noshow")
            ->assertStatus(200)
            ->assertJsonPath('data.no_show_count', 0);

        // الآن يستطيع السائق الحجز مجدداً
        Passport::actingAs($driver);
        $this->postJson('/api/v1/reservations', [
            'vehicle_id'  => $vehicle->id,
            'charger_id'  => $charger->id,
            'current_soc' => 20,
            'target_soc'  => 80,
            'date'        => now()->addDay()->toDateString(),
            'start_time'  => '11:00',
        ])->assertStatus(201);
    }

    public function test_marking_charger_maintenance_cancels_confirmed_reservations_without_penalty(): void
    {
        $driver   = User::where('email', 'driver@ecar.com')->firstOrFail();
        $manager1 = User::where('email', 'manager1@ecar.com')->firstOrFail();
        $site1    = Station::where('name', 'محطة الشام المركزية - المزة')->firstOrFail();
        $vehicle  = Vehicle::where('user_id', $driver->id)->where('model', 'Model 3')->firstOrFail();
        $charger  = Charger::where('station_id', $site1->id)->where('code', 'AC-22-T2')->firstOrFail();
        $conn     = Connector::where('charger_id', $charger->id)->firstOrFail();

        $res = Reservation::create([
            'user_id'                => $driver->id,
            'vehicle_id'             => $vehicle->id,
            'station_id'             => $site1->id,
            'charger_id'             => $charger->id,
            'connector_id'           => $conn->id,
            'date'                   => now()->addDay()->toDateString(),
            'start_time'             => '15:00:00',
            'arrival_deadline'       => '15:10:00',
            'current_soc_at_booking' => 20,
            'target_soc'             => 80,
            'energy_required_kwh'    => 45,
            'estimated_duration_min' => 246,
            'estimated_end_time'     => '19:06:00',
            'status'                 => 'Confirmed',
        ]);

        Passport::actingAs($manager1);
        $response = $this->putJson("/api/v1/admin/chargers/{$charger->id}/status", [
            'status' => 'Maintenance',
        ]);

        $response
            ->assertStatus(200)
            ->assertJsonPath('data.cancelled_reservations', 1);

        $res->refresh();
        $this->assertEquals('Cancelled', $res->status);
        $this->assertEquals('ChargerUnavailable', $res->cancellation_reason);
        $this->assertEquals(0, $driver->fresh()->no_show_count);
    }
}
