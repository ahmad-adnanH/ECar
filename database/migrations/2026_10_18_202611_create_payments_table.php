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
    Schema::create('payments', function (Blueprint $table) {
        $table->id();
        $table->foreignId('user_id')->constrained('users')->onDelete('cascade'); //[cite: 37]
        $table->foreignId('session_id')->constrained('charging_sessions')->onDelete('cascade'); // ربط الدفع بجلسة الشحن[cite: 10, 37]

        $table->decimal('energy_cost', 10, 2)->default(0); // تكلفة الطاقة[cite: 10]
        $table->decimal('overstay_fee', 10, 2)->default(0); // رسوم التأخير[cite: 10]
        $table->decimal('total_amount', 10, 2); // المبلغ النهائي الإجمالي[cite: 11, 37]

        $table->enum('payment_method', ['Wallet', 'Cash', 'Stripe'])->nullable(); // طريقة الدفع[cite: 37]
        $table->enum('status', ['Pending', 'Paid', 'Failed', 'Refunded'])->default('Pending'); // حالة الدفع[cite: 11, 37]

        $table->string('transaction_reference')->nullable(); // مرجع العملية (مثلاً من Stripe)[cite: 37]
        $table->timestamp('paid_at')->nullable(); // وقت الدفع[cite: 11]
        $table->timestamps();
    });
}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
