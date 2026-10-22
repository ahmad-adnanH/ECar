<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chargers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('station_id')->constrained('stations')->onDelete('cascade'); // ربط الشاحن بالمحطة[cite: 37]
            $table->string('code'); // مثل AC-22-T2 أو DC-50-CCS
            $table->enum('type', ['AC', 'DC']); // نوع الشحن[cite: 39]
            $table->integer('max_power_kw'); // القدرة القصوى للشاحن بـ kW[cite: 39]
            // الحالات المعتمدة للشاحن[cite: 39]
            $table->enum('status', [
                'Available',
                'Reserved',
                'Busy',
                'Charging Completed',
                'Maintenance',
                'Out of Service'
            ])->default('Available');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chargers');
    }
};
