<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class VehicleSeeder extends Seeder
{
    public function run(): void
    {
        // يجب أن يكون هناك مستخدم واحد على الأقل ليتم ربط السيارات به.
        // سنفترض أن المستخدم الأول له id = 1
        $userId = 1;

        $vehicles = [
            ['user_id' => $userId, 'manufacturer' => 'Tesla', 'model' => 'Model 3', 'year' => 2025, 'battery_capacity' => 75, 'ac_max' => 11, 'dc_max' => 250, 'connectors' => 'Type 2, CCS2', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $userId, 'manufacturer' => 'Tesla', 'model' => 'Model Y', 'year' => 2025, 'battery_capacity' => 75, 'ac_max' => 11, 'dc_max' => 250, 'connectors' => 'Type 2, CCS2', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $userId, 'manufacturer' => 'Volkswagen', 'model' => 'ID.4', 'year' => 2025, 'battery_capacity' => 77, 'ac_max' => 11, 'dc_max' => 135, 'connectors' => 'Type 2, CCS2', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $userId, 'manufacturer' => 'Hyundai', 'model' => 'Ioniq 5', 'year' => 2025, 'battery_capacity' => 84, 'ac_max' => 11, 'dc_max' => 235, 'connectors' => 'Type 2, CCS2', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $userId, 'manufacturer' => 'Kia', 'model' => 'EV6', 'year' => 2025, 'battery_capacity' => 84, 'ac_max' => 11, 'dc_max' => 240, 'connectors' => 'Type 2, CCS2', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $userId, 'manufacturer' => 'BMW', 'model' => 'i4', 'year' => 2025, 'battery_capacity' => 84, 'ac_max' => 11, 'dc_max' => 205, 'connectors' => 'Type 2, CCS2', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $userId, 'manufacturer' => 'Mercedes-Benz', 'model' => 'EQE', 'year' => 2025, 'battery_capacity' => 90, 'ac_max' => 11, 'dc_max' => 170, 'connectors' => 'Type 2, CCS2', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $userId, 'manufacturer' => 'Audi', 'model' => 'Q4 e-tron', 'year' => 2025, 'battery_capacity' => 82, 'ac_max' => 11, 'dc_max' => 135, 'connectors' => 'Type 2, CCS2', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $userId, 'manufacturer' => 'Nissan', 'model' => 'Leaf', 'year' => 2024, 'battery_capacity' => 40, 'ac_max' => 6.6, 'dc_max' => 46, 'connectors' => 'Type 2, CHAdeMO', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $userId, 'manufacturer' => 'Mitsubishi', 'model' => 'Outlander PHEV', 'year' => 2024, 'battery_capacity' => 20, 'ac_max' => 3.7, 'dc_max' => 22, 'connectors' => 'Type 2, CHAdeMO', 'created_at' => now(), 'updated_at' => now()],
        ];

        DB::table('vehicles')->insert($vehicles);
    }
}
