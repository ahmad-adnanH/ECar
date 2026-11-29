<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StationChargerSeeder extends Seeder
{
    public function run(): void
    {
        // 1. إنشاء محطة تجريبية
        $stationId = DB::table('stations')->insertGetId([
            'name'       => 'Main EV Station',
            'address'    => '123 Tech Street',
            'city'       => 'Damascus',
            'latitude'   => 33.5138,
            'longitude'  => 36.2765,
            'status'     => 'Active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 2. إدخال الشواحن المعتمدة
        $chargers = [
            ['station_id' => $stationId, 'code' => 'AC-07-T2',   'type' => 'AC', 'max_power_kw' => 7,   'status' => 'Available', 'created_at' => now(), 'updated_at' => now()],
            ['station_id' => $stationId, 'code' => 'AC-11-T2',   'type' => 'AC', 'max_power_kw' => 11,  'status' => 'Available', 'created_at' => now(), 'updated_at' => now()],
            ['station_id' => $stationId, 'code' => 'AC-22-T2',   'type' => 'AC', 'max_power_kw' => 22,  'status' => 'Available', 'created_at' => now(), 'updated_at' => now()],
            ['station_id' => $stationId, 'code' => 'DC-50-CCS',  'type' => 'DC', 'max_power_kw' => 50,  'status' => 'Available', 'created_at' => now(), 'updated_at' => now()],
            ['station_id' => $stationId, 'code' => 'DC-100-CCS', 'type' => 'DC', 'max_power_kw' => 100, 'status' => 'Available', 'created_at' => now(), 'updated_at' => now()],
            ['station_id' => $stationId, 'code' => 'DC-150-CCS', 'type' => 'DC', 'max_power_kw' => 150, 'status' => 'Available', 'created_at' => now(), 'updated_at' => now()],
            ['station_id' => $stationId, 'code' => 'DC-250-CCS', 'type' => 'DC', 'max_power_kw' => 250, 'status' => 'Available', 'created_at' => now(), 'updated_at' => now()],
            ['station_id' => $stationId, 'code' => 'DC-50-CHA',  'type' => 'DC', 'max_power_kw' => 50,  'status' => 'Available', 'created_at' => now(), 'updated_at' => now()],
            ['station_id' => $stationId, 'code' => 'DC-100-CHA', 'type' => 'DC', 'max_power_kw' => 100, 'status' => 'Available', 'created_at' => now(), 'updated_at' => now()],
        ];

        DB::table('chargers')->insert($chargers);

        // 3. إدخال المقابس (Connectors) الخاصة بكل شاحن
        $chargerRecords = DB::table('chargers')->where('station_id', $stationId)->get();
        $connectors = [];

        foreach ($chargerRecords as $charger) {
            $type = 'Type 2';
            if (str_contains($charger->code, 'CCS')) {
                $type = 'CCS2';
            }
            if (str_contains($charger->code, 'CHA')) {
                $type = 'CHAdeMO';
            }

            $connectors[] = [
                'charger_id'       => $charger->id,
                'connector_number' => 1,
                'connector_type'   => $type,
                'power_type'       => $charger->type,
                'max_power_kw'     => $charger->max_power_kw,
                'status'           => 'Available',
                'created_at'       => now(),
                'updated_at'       => now(),
            ];
        }

        DB::table('connectors')->insert($connectors);
    }
}
