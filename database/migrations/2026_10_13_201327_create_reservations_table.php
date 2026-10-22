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
    Schema::create('reservations', function (Blueprint $table) {
        $table->id();
        $table->foreignId('user_id')->constrained('users')->onDelete('cascade'); //[cite: 10]
        $table->foreignId('vehicle_id')->constrained('vehicles')->onDelete('cascade'); //[cite: 10]
        $table->foreignId('station_id')->constrained('stations')->onDelete('cascade'); //[cite: 10]
        $table->foreignId('charger_id')->constrained('chargers')->onDelete('cascade'); //[cite: 10]
        $table->foreignId('connector_id')->constrained('connectors')->onDelete('cascade'); //[cite: 10]

        $table->date('date'); // تاريخ الحجز[cite: 10]
        $table->time('start_time'); // وقت بداية الحجز[cite: 10]
        $table->time('arrival_deadline'); // آخر وقت مسموح للوصول (start_time + 10 mins)[cite: 10]

        $table->decimal('current_soc_at_booking', 5, 2); // SOC الحالي الذي أدخله المستخدم[cite: 10]
        $table->decimal('target_soc', 5, 2); // SOC المستهدف[cite: 10]

        $table->decimal('energy_required_kwh', 8, 2); // الطاقة المطلوبة تقديرياً[cite: 10]
        $table->integer('estimated_duration_min'); // المدة التقديرية بالدقائق[cite: 10]
        $table->time('estimated_end_time'); // وقت النهاية التقديري[cite: 10]

        $table->enum('status', ['Confirmed', 'Cancelled', 'NoShow', 'Completed'])->default('Confirmed'); //[cite: 10]
        $table->enum('cancelled_by', ['User', 'System', 'Manager'])->nullable(); //[cite: 10]
        $table->string('cancellation_reason')->nullable(); //[cite: 10]
        $table->timestamp('cancelled_at')->nullable(); //[cite: 10]

        $table->timestamps();
    });
}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reservations');
    }
};
