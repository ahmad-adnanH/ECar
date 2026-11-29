<?php

namespace Tests\Feature;

use App\Models\Charger;
use App\Models\ChargingSession;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Wallet;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ChargingLifecycleTest extends TestCase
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

    public function test_full_energy_based_charging_payment_and_review_lifecycle(): void
    {
        $driver   = User::where('email', 'driver@ecar.com')->firstOrFail();
        $manager1 = User::where('email', 'manager1@ecar.com')->firstOrFail();

        $site1 = Station::where('name', 'محطة الشام المركزية - المزة')->firstOrFail();
        $site2 = Station::where('name', 'محطة ساحة الأمويين فائقة السرعة')->firstOrFail();

        $teslaModel3 = Vehicle::where('user_id', $driver->id)
            ->where('manufacturer', 'Tesla')
            ->where('model', 'Model 3')
            ->firstOrFail();

        $dc50Charger = Charger::where('station_id', $site1->id)
            ->where('code', 'DC-50-CCS')
            ->firstOrFail();

        // 1. البحث عن المحطات مع حساب المسافة ورابط Google Maps (FR-032, FR-033, FR-046)
        $stationsRes = $this->getJson('/api/v1/stations?user_lat=33.5102&user_lng=36.2654&sort_by=distance&only_available=1');
        $stationsRes
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => [['id', 'name', 'distance_km', 'google_maps_url']]]);

        Passport::actingAs($driver);

        // 2. التحقق من فلترة الشواحن المتوافقة (FR-054 / Compatibility)
        $compatRes = $this->postJson('/api/v1/reservations/compatible-chargers', [
            'vehicle_id' => $teslaModel3->id,
            'station_id' => $site1->id,
        ]);
        $compatRes
            ->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->assertNotEmpty($compatRes->json('data.compatible_chargers'));

        // 3. التحقق من دقة معادلة الطاقة والوقت والتكلفة (75kWh * 60% = 45kWh @ 50kW => 54 min, 180,000 SYP)
        $estimateRes = $this->postJson('/api/v1/reservations/estimate', [
            'vehicle_id'  => $teslaModel3->id,
            'charger_id'  => $dc50Charger->id,
            'current_soc' => 20,
            'target_soc'  => 80,
        ]);
        $estimateRes
            ->assertStatus(200)
            ->assertJsonPath('data.actual_power_kw', 50)
            ->assertJsonPath('data.energy_required_kwh', 45)
            ->assertJsonPath('data.estimated_duration_min', 54)
            ->assertJsonPath('data.estimated_cost_syp', 180000);

        // 4. إنشاء الحجز المعتمد على الطاقة
        $bookingDate = now()->addDay()->toDateString();
        $resCreate = $this->postJson('/api/v1/reservations', [
            'vehicle_id'  => $teslaModel3->id,
            'charger_id'  => $dc50Charger->id,
            'current_soc' => 20,
            'target_soc'  => 80,
            'date'        => $bookingDate,
            'start_time'  => '10:00',
        ]);
        $resCreate
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'Confirmed');

        $reservationId = $resCreate->json('data.id');

        // 5. منع الحجز المتداخل على نفس الشاحن (FR-054)
        $this->postJson('/api/v1/reservations', [
            'vehicle_id'  => $teslaModel3->id,
            'charger_id'  => $dc50Charger->id,
            'current_soc' => 20,
            'target_soc'  => 50,
            'date'        => $bookingDate,
            'start_time'  => '10:20',
        ])->assertStatus(422);

        // 6. السماح بحجز مستقبلي غير متداخل رغم تحول الشاحن إلى Reserved
        $secondDriver = User::factory()->create(['is_admin' => 0, 'status' => 'active']);
        $secondVehicle = Vehicle::create([
            'user_id'          => $secondDriver->id,
            'manufacturer'     => 'Tesla',
            'model'            => 'Model Y',
            'year'             => 2025,
            'battery_capacity' => 75,
            'ac_max'           => 11,
            'dc_max'           => 250,
            'connectors'       => 'Type 2, CCS2',
            'is_default'       => true,
        ]);
        Passport::actingAs($secondDriver);
        $this->postJson('/api/v1/reservations', [
            'vehicle_id'  => $secondVehicle->id,
            'charger_id'  => $dc50Charger->id,
            'current_soc' => 30,
            'target_soc'  => 60,
            'date'        => $bookingDate,
            'start_time'  => '14:00',
        ])->assertStatus(201);

        // 7. منع التقييم قبل إتمام جلسة شحن في المحطة (BR-012)
        Passport::actingAs($driver);
        $this->postJson('/api/v1/reviews', [
            'station_id' => $site1->id,
            'rating'     => 5,
            'comment'    => 'محطة ممتازة',
        ])->assertStatus(403);

        // 8. عزل مدير المحطة 1 عن شواحن المحطة 2
        Passport::actingAs($manager1);
        $site2Charger = Charger::where('station_id', $site2->id)->firstOrFail();
        $this->putJson("/api/v1/admin/chargers/{$site2Charger->id}/status", [
            'status' => 'Maintenance',
        ])->assertStatus(403);

        // 9. بدء جلسة الشحن وتثبيت السعر (FR-075)
        $startRes = $this->postJson("/api/v1/admin/reservations/{$reservationId}/start-charging");
        $startRes
            ->assertStatus(201)
            ->assertJsonPath('data.charging_status', 'InProgress');

        $sessionId = $startRes->json('data.id');
        $session = ChargingSession::findOrFail($sessionId);
        $this->assertEquals(4000, (float) $session->price_per_kwh);
        $this->assertEquals('Busy', $dc50Charger->fresh()->status);

        // محاكاة مرور 30 دقيقة من الشحن الفعلي ثم إيقاف الشحن من المدير
        $session->update(['actual_start_time' => now()->subMinutes(30)]);

        $stopRes = $this->postJson("/api/v1/admin/charging/sessions/{$sessionId}/stop", [
            'reason' => 'ManagerStop',
        ]);
        $stopRes
            ->assertStatus(200)
            ->assertJsonPath('data.charging_status', 'Completed');
        $this->assertEquals('Charging Completed', $dc50Charger->fresh()->status);

        // 10. تأكيد المغادرة بعد تجاوز فترة السماح بـ 12 دقيقة => غرامة 3 فترات * 5000 = 15,000 ل.س
        $session->refresh();
        $session->update(['grace_period_end_time' => now()->subMinutes(12)]);

        $depRes = $this->postJson("/api/v1/admin/charging/sessions/{$sessionId}/departure");
        $depRes
            ->assertStatus(200)
            ->assertJsonPath('data.payment.status', 'Pending');

        $this->assertEquals(15000, (float) $depRes->json('data.session.overstay_fee_accrued'));

        // 11. سداد الفاتورة عبر المحفظة الإلكترونية وخصم الرصيد
        $walletBefore = (float) Wallet::where('user_id', $driver->id)->value('balance');
        $totalAmount  = (float) $depRes->json('data.payment.total_amount');

        Passport::actingAs($driver);
        $payRes = $this->postJson('/api/v1/payments/process', [
            'session_id'     => $sessionId,
            'payment_method' => 'Wallet',
        ]);
        $payRes
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'Paid');

        $walletAfter = (float) Wallet::where('user_id', $driver->id)->value('balance');
        $this->assertEquals($walletBefore - $totalAmount, $walletAfter);

        // 12. السماح بالتقييم الآن بعد اكتمال جلسة الشحن (BR-012)
        $this->postJson('/api/v1/reviews', [
            'station_id' => $site1->id,
            'rating'     => 5,
            'comment'    => 'خدمة شحن سريعة وممتازة',
        ])->assertStatus(201);
    }
}
