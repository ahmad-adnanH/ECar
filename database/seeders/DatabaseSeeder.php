<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use App\Models\Station;
use App\Models\Charger;
use App\Models\Connector;
use App\Models\Vehicle;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (Schema::hasTable('users') && !Schema::hasColumn('users', 'station_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('station_id')->nullable()->after('is_admin');
            });
        }

        // 0. زرع الصلاحيات والأدوار القياسية (Spatie RBAC)
        $permissions = [
            'users.view', 'users.create', 'users.update', 'users.delete',
            'stations.view', 'stations.create', 'stations.update', 'stations.delete',
            'chargers.view', 'chargers.create', 'chargers.update', 'chargers.delete',
            'reservations.view', 'reservations.create', 'reservations.update', 'reservations.delete',
            'sessions.view', 'sessions.create', 'sessions.update', 'sessions.delete',
            'pricing.view', 'pricing.create', 'pricing.update', 'pricing.delete',
            'payments.view', 'payments.create', 'payments.update', 'payments.delete',
            'tickets.view', 'tickets.create', 'tickets.update', 'tickets.delete',
            'roles.view', 'roles.create', 'roles.update', 'roles.delete',
            'reports.view',
        ];

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $superAdminRole = Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        $superAdminRole->syncPermissions($permissions);

        $managerRole = Role::firstOrCreate(['name' => 'station-manager', 'guard_name' => 'web']);
        $managerRole->syncPermissions([
            'users.view', 'stations.view', 'chargers.view', 'chargers.create', 'chargers.update',
            'reservations.view', 'reservations.update', 'sessions.view', 'sessions.create', 'sessions.update',
            'payments.view', 'payments.create', 'reports.view',
        ]);

        $supportRole = Role::firstOrCreate(['name' => 'support-staff', 'guard_name' => 'web']);
        $supportRole->syncPermissions([
            'users.view', 'reservations.view', 'sessions.view', 'tickets.view', 'tickets.update',
        ]);

        $evUserRole = Role::firstOrCreate(['name' => 'ev-user', 'guard_name' => 'web']);
        $evUserRole->syncPermissions([
            'stations.view', 'chargers.view', 'reservations.view', 'reservations.create',
            'sessions.view', 'payments.view', 'payments.create', 'tickets.view', 'tickets.create',
        ]);

        // زرع التسعير الافتراضي
        if (Schema::hasTable('pricing') && DB::table('pricing')->count() === 0) {
            DB::table('pricing')->insert([
                'ac_price_syp'     => 2500,
                'dc_price_syp'     => 4000,
                'overstay_fee_syp' => 5000,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
        }

        // 1. إنشاء حساب المشرف العام الأول (Super Admin) وحساب السائق التجريبي
        $superAdmin = User::updateOrCreate(
            ['email' => 'admin@ecar.com'],
            [
                'full_name'         => 'المشرف العام - ECar Syria',
                'phone'             => '0911111111',
                'password'          => Hash::make('password123'),
                'status'            => 'active',
                'is_admin'          => 2,
                'email_verified_at' => now(),
                'phone_verified_at' => now(),
            ]
        );
        $superAdmin->syncRoles(['super-admin']);
        Wallet::firstOrCreate(['user_id' => $superAdmin->id], ['balance' => 1000000]);

        $demoDriver = User::updateOrCreate(
            ['email' => 'driver@ecar.com'],
            [
                'full_name'         => 'أحمد عدنان (سائق تجريبي)',
                'phone'             => '0933333333',
                'password'          => Hash::make('password123'),
                'status'            => 'active',
                'is_admin'          => 0,
                'email_verified_at' => now(),
                'phone_verified_at' => now(),
            ]
        );
        $demoDriver->syncRoles(['ev-user']);
        Wallet::firstOrCreate(['user_id' => $demoDriver->id], ['balance' => 250000]);

        // 2. إنشاء المحطات الـ 3 الرئيسية (Site 1, Site 2, Site 3)
        $stationsData = [
            1 => [
                'name'          => 'محطة الشام المركزية - المزة',
                'city'          => 'دمشق',
                'address'       => 'أوتوستراد المزة - جانب حديقة الجاحظ',
                'latitude'      => 33.5102,
                'longitude'     => 36.2654,
                'description'   => 'محطة شحن AC و DC سريعة مجهزة بشواحن ABB المعتمدة.',
                'working_hours' => '24/7',
                'status'        => 'Active',
            ],
            2 => [
                'name'          => 'محطة ساحة الأمويين فائقة السرعة',
                'city'          => 'دمشق',
                'address'       => 'ساحة الأمويين - مدخل معرض دمشق الدولي القديم',
                'latitude'      => 33.5158,
                'longitude'     => 36.2795,
                'description'   => 'محطة شحن سريع وفائق السرعة DC Ultra Fast بقدرات تصل إلى 250kW.',
                'working_hours' => '24/7',
                'status'        => 'Active',
            ],
            3 => [
                'name'          => 'محطة كفرسوسة الذكية (CHAdeMO)',
                'city'          => 'دمشق',
                'address'       => 'تنظيم كفرسوسة - مقابل شام سيتي سنتر',
                'latitude'      => 33.4985,
                'longitude'     => 36.2680,
                'description'   => 'محطة مخصصة للشحن السريع بمقابس CHAdeMO.',
                'working_hours' => '24/7',
                'status'        => 'Active',
            ],
        ];

        $stationModels = [];
        foreach ($stationsData as $siteNum => $stData) {
            $stationModels[$siteNum] = Station::updateOrCreate(
                ['name' => $stData['name']],
                $stData
            );
        }

        // تعيين مدير محطة تجريبي للمحطة الأولى
        $stationManager = User::updateOrCreate(
            ['email' => 'manager1@ecar.com'],
            [
                'full_name'         => 'مدير محطة الشام المركزية',
                'phone'             => '0922222222',
                'password'          => Hash::make('password123'),
                'status'            => 'active',
                'is_admin'          => 1,
                'station_id'        => $stationModels[1]->id,
                'email_verified_at' => now(),
                'phone_verified_at' => now(),
            ]
        );
        $stationManager->syncRoles(['station-manager']);
        Wallet::firstOrCreate(['user_id' => $stationManager->id], ['balance' => 500000]);

        // 3. إدخال الشواحن الـ 9 المعتمدة ومقابسها
        $approvedChargers = [
            ['site' => 1, 'code' => 'AC-07-T2',   'type' => 'AC', 'power' => 7,   'connector' => 'Type 2'],
            ['site' => 1, 'code' => 'AC-11-T2',   'type' => 'AC', 'power' => 11,  'connector' => 'Type 2'],
            ['site' => 1, 'code' => 'AC-22-T2',   'type' => 'AC', 'power' => 22,  'connector' => 'Type 2'],
            ['site' => 1, 'code' => 'DC-50-CCS',  'type' => 'DC', 'power' => 50,  'connector' => 'CCS2'],
            ['site' => 2, 'code' => 'DC-100-CCS', 'type' => 'DC', 'power' => 100, 'connector' => 'CCS2'],
            ['site' => 2, 'code' => 'DC-150-CCS', 'type' => 'DC', 'power' => 150, 'connector' => 'CCS2'],
            ['site' => 2, 'code' => 'DC-250-CCS', 'type' => 'DC', 'power' => 250, 'connector' => 'CCS2'],
            ['site' => 3, 'code' => 'DC-50-CHA',  'type' => 'DC', 'power' => 50,  'connector' => 'CHAdeMO'],
            ['site' => 3, 'code' => 'DC-100-CHA', 'type' => 'DC', 'power' => 100, 'connector' => 'CHAdeMO'],
        ];

        foreach ($approvedChargers as $chData) {
            $stationId = $stationModels[$chData['site']]->id;

            $charger = Charger::updateOrCreate(
                ['code' => $chData['code'], 'station_id' => $stationId],
                [
                    'type'         => $chData['type'],
                    'max_power_kw' => $chData['power'],
                    'status'       => 'Available',
                ]
            );

            Connector::updateOrCreate(
                ['charger_id' => $charger->id, 'connector_number' => 1],
                [
                    'connector_type' => $chData['connector'],
                    'power_type'     => $chData['type'],
                    'max_power_kw'   => $chData['power'],
                    'status'         => 'Available',
                ]
            );
        }

        // 4. إدخال السيارات الـ 10 المعتمدة في الـ Dataset
        $approvedVehicles = [
            ['manufacturer' => 'Tesla',         'model' => 'Model 3',        'year' => 2025, 'battery_capacity' => 75, 'ac_max' => 11,  'dc_max' => 250, 'connectors' => 'Type 2, CCS2',    'is_default' => true],
            ['manufacturer' => 'Tesla',         'model' => 'Model Y',        'year' => 2025, 'battery_capacity' => 75, 'ac_max' => 11,  'dc_max' => 250, 'connectors' => 'Type 2, CCS2',    'is_default' => false],
            ['manufacturer' => 'Volkswagen',    'model' => 'ID.4',           'year' => 2025, 'battery_capacity' => 77, 'ac_max' => 11,  'dc_max' => 135, 'connectors' => 'Type 2, CCS2',    'is_default' => false],
            ['manufacturer' => 'Hyundai',       'model' => 'Ioniq 5',        'year' => 2025, 'battery_capacity' => 84, 'ac_max' => 11,  'dc_max' => 235, 'connectors' => 'Type 2, CCS2',    'is_default' => false],
            ['manufacturer' => 'Kia',           'model' => 'EV6',            'year' => 2025, 'battery_capacity' => 84, 'ac_max' => 11,  'dc_max' => 240, 'connectors' => 'Type 2, CCS2',    'is_default' => false],
            ['manufacturer' => 'BMW',           'model' => 'i4',             'year' => 2025, 'battery_capacity' => 84, 'ac_max' => 11,  'dc_max' => 205, 'connectors' => 'Type 2, CCS2',    'is_default' => false],
            ['manufacturer' => 'Mercedes-Benz', 'model' => 'EQE',            'year' => 2025, 'battery_capacity' => 90, 'ac_max' => 11,  'dc_max' => 170, 'connectors' => 'Type 2, CCS2',    'is_default' => false],
            ['manufacturer' => 'Audi',          'model' => 'Q4 e-tron',      'year' => 2025, 'battery_capacity' => 82, 'ac_max' => 11,  'dc_max' => 135, 'connectors' => 'Type 2, CCS2',    'is_default' => false],
            ['manufacturer' => 'Nissan',        'model' => 'Leaf',           'year' => 2024, 'battery_capacity' => 40, 'ac_max' => 6.6, 'dc_max' => 46,  'connectors' => 'Type 2, CHAdeMO', 'is_default' => false],
            ['manufacturer' => 'Mitsubishi',    'model' => 'Outlander PHEV', 'year' => 2024, 'battery_capacity' => 20, 'ac_max' => 3.7, 'dc_max' => 22,  'connectors' => 'Type 2, CHAdeMO', 'is_default' => false],
        ];

        foreach ($approvedVehicles as $vData) {
            Vehicle::updateOrCreate(
                [
                    'user_id'      => $demoDriver->id,
                    'manufacturer' => $vData['manufacturer'],
                    'model'        => $vData['model'],
                ],
                $vData
            );
        }
    }
}
