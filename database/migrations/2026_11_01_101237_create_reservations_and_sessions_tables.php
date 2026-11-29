<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. جدول الحجوزات (Reservations)
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
            $table->foreignId('station_id')->constrained('stations')->cascadeOnDelete();
            $table->foreignId('charger_id')->constrained('chargers')->cascadeOnDelete();
            $table->foreignId('connector_id')->nullable()->constrained('connectors')->nullOnDelete();
            $table->date('date');
            $table->time('start_time');
            $table->time('arrival_deadline'); // start_time + 10 minutes
            $table->decimal('current_soc_at_booking', 5, 2);
            $table->decimal('target_soc', 5, 2);
            $table->decimal('energy_required_kwh', 8, 2);
            $table->unsignedInteger('estimated_duration_min');
            $table->time('estimated_end_time');
            $table->string('status')->default('Confirmed'); // Confirmed, Cancelled, NoShow, Completed
            $table->string('cancelled_by')->nullable(); // User, System, Manager
            $table->string('cancellation_reason')->nullable(); // LateCancellation, LateArrival, etc.
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        // 2. جدول جلسات الشحن (Charging Sessions)
        Schema::create('charging_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->timestamp('actual_start_time')->nullable();
            $table->timestamp('actual_end_time')->nullable();
            $table->decimal('current_soc', 5, 2)->default(0);
            $table->decimal('target_soc', 5, 2)->default(80);
            $table->decimal('energy_delivered_kwh', 8, 2)->default(0);
            $table->decimal('actual_power_kw', 8, 2)->default(0);
            $table->string('charging_status')->default('InProgress'); // InProgress, Completed
            $table->string('session_end_reason')->nullable(); // TargetReached, ManagerStop, UserStop
            $table->timestamp('grace_period_end_time')->nullable(); // actual_end_time + 10 minutes
            $table->decimal('overstay_fee_accrued', 12, 2)->default(0);
            $table->timestamp('vacated_at')->nullable();
            $table->decimal('final_cost', 12, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('charging_sessions');
        Schema::dropIfExists('reservations');
    }
};
