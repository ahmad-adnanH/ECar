<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. جدول المحطات (Stations)
        Schema::create('stations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('address');
            $table->string('city');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('working_hours')->default('24/7');
            $table->enum('status', ['Active', 'Maintenance', 'Inactive'])->default('Active');
            $table->timestamps();
        });

        // 2. جدول أجهزة الشحن (Chargers)
        Schema::create('chargers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('station_id')->constrained('stations')->cascadeOnDelete();
            $table->string('code'); // مثل AC-22-T2 أو DC-100-CCS
            $table->enum('type', ['AC', 'DC']);
            $table->decimal('max_power_kw', 8, 2);
            $table->string('status')->default('Available'); // Available, Reserved, Busy, Charging Completed, Maintenance, OutOfService
            $table->timestamps();
        });

        // 3. جدول المقابس (Connectors)
        Schema::create('connectors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('charger_id')->constrained('chargers')->cascadeOnDelete();
            $table->unsignedInteger('connector_number')->default(1);
            $table->string('connector_type'); // Type 2, CCS2, CHAdeMO
            $table->enum('power_type', ['AC', 'DC']);
            $table->decimal('max_power_kw', 8, 2);
            $table->string('status')->default('Available');
            $table->timestamps();
        });

        // 4. جدول المركبات (Vehicles)
        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('manufacturer');
            $table->string('model');
            $table->integer('year')->default(2025);
            $table->decimal('battery_capacity', 8, 2);
            $table->decimal('ac_max', 8, 2)->default(11);
            $table->decimal('dc_max', 8, 2)->default(100);
            $table->string('connectors')->default('Type 2, CCS2');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicles');
        Schema::dropIfExists('connectors');
        Schema::dropIfExists('chargers');
        Schema::dropIfExists('stations');
    }
};
