<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuthAndRbacTest extends TestCase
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

    public function test_ev_user_must_verify_phone_otp_before_login(): void
    {
        // 1. تسجيل حساب سائق جديد عبر رقم الهاتف
        $registerResponse = $this->postJson('/api/v1/auth/register', [
            'full_name' => 'سائق اختبار جديد',
            'phone'     => '0944556677',
            'email'     => 'newdriver@example.com',
            'password'  => 'secret123',
        ]);

        $registerResponse
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.requires_otp', true);

        // 2. محاولة الدخول قبل التحقق من OTP يجب أن تُرفض بـ 403
        $blockedLogin = $this->postJson('/api/v1/auth/login', [
            'phone'    => '0944556677',
            'password' => 'secret123',
        ]);

        $blockedLogin
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.requires_otp', true);

        // 3. قراءة رمز OTP المحفوظ وتفعيل رقم الهاتف
        $otpRecord = DB::table('password_reset_tokens')
            ->where('email', '0944556677')
            ->first();

        $this->assertNotNull($otpRecord);

        $verifyResponse = $this->postJson('/api/v1/auth/verify-otp', [
            'phone'    => '0944556677',
            'otp_code' => $otpRecord->token,
        ]);

        $verifyResponse
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $user = User::where('phone', '0944556677')->first();
        $this->assertNotNull($user->phone_verified_at);
    }

    public function test_rbac_blocks_ev_user_and_restricts_station_manager_permissions(): void
    {
        $driver = User::where('email', 'driver@ecar.com')->firstOrFail();
        $manager = User::where('email', 'manager1@ecar.com')->firstOrFail();

        // السائق العادي ممنوع من الوصول لمسارات الإدارة
        Passport::actingAs($driver);
        $this->getJson('/api/v1/admin/roles')->assertStatus(403);
        $this->getJson('/api/v1/admin/dashboard/stats')->assertStatus(403);

        // مدير المحطة يملك reports.view ولا يملك pricing.update
        Passport::actingAs($manager);
        $this->getJson('/api/v1/admin/dashboard/stats')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->postJson('/api/v1/admin/pricing', [
            'ac_price_syp'     => 3000,
            'dc_price_syp'     => 4500,
            'overstay_fee_syp' => 6000,
        ])->assertStatus(403);
    }

    public function test_super_admin_can_manage_custom_roles_but_cannot_delete_default_roles(): void
    {
        $superAdmin = User::where('email', 'admin@ecar.com')->firstOrFail();
        Passport::actingAs($superAdmin);

        // إنشاء دور مخصص جديد
        $createRole = $this->postJson('/api/v1/admin/roles', [
            'name'        => 'finance-auditor',
            'permissions' => ['payments.view', 'reports.view'],
        ]);

        $createRole
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'finance-auditor');

        $roleId = $createRole->json('data.id');

        // حذف الدور المخصص غير المرتبط بمستخدمين ينجح (FR-012)
        $this->deleteJson("/api/v1/admin/roles/{$roleId}")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        // محاولة حذف دور أساسي ثابت (ev-user) تُرفض بـ 422
        $evRoleId = DB::table('roles')->where('name', 'ev-user')->value('id');
        $this->deleteJson("/api/v1/admin/roles/{$evRoleId}")
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }
}
