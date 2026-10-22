<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
public function up(): void
{
    Schema::create('charging_sessions', function (Blueprint $table) {
        $table->id();
        $table->foreignId('reservation_id')->constrained('reservations')->onDelete('cascade'); // علاقة 1:1 مع الحجز[cite: 10]

        $table->timestamp('actual_start_time')->nullable(); // وقت بدء الشحن الفعلي[cite: 10]
        $table->timestamp('actual_end_time')->nullable(); // وقت انتهاء الشحن الفعلي[cite: 10]

        $table->decimal('current_soc', 5, 2); // آخر SOC محاكى[cite: 10]
        $table->decimal('target_soc', 5, 2); // نسخة ثابتة من Target SOC[cite: 10]

        $table->decimal('energy_delivered_kwh', 8, 2)->default(0); // الطاقة التي تم شحنها فعلياً[cite: 10]
        $table->decimal('actual_power_kw', 8, 2); // القدرة المستخدمة في المحاكاة[cite: 10]

        $table->enum('charging_status', ['InProgress', 'Completed'])->default('InProgress'); // حالة الجلسة[cite: 10]
        $table->enum('session_end_reason', ['TargetReached', 'ManagerStop', 'UserStop'])->nullable(); // سبب الإنهاء[cite: 10]

        $table->timestamp('grace_period_end_time')->nullable(); // وقت انتهاء فترة السماح (النهاية + 10 دقائق)[cite: 10]
        $table->decimal('overstay_fee_accrued', 10, 2)->default(0); // إجمالي رسوم التأخير[cite: 10]
        $table->timestamp('vacated_at')->nullable(); // وقت تأكيد مدير المحطة للمغادرة[cite: 10]

        $table->decimal('final_cost', 10, 2)->default(0); // التكلفة النهائية[cite: 10]

        $table->timestamps();
    });
}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('charging_sessions');
    }
};
