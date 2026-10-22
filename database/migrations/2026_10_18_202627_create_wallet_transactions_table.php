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
    Schema::create('wallet_transactions', function (Blueprint $table) {
        $table->id();
        $table->foreignId('wallet_id')->constrained('wallets')->onDelete('cascade'); // ربط الحركة بالمحفظة[cite: 37]
        $table->enum('type', ['Deposit', 'Charging Payment', 'Refund', 'Adjustment']); // نوع الحركة[cite: 37]
        $table->decimal('amount', 10, 2); // قيمة الحركة[cite: 37]
        $table->decimal('balance_after', 10, 2); // الرصيد بعد الحركة[cite: 37]
        $table->string('reference')->nullable(); // مرجع الحركة (مثلاً رقم جلسة الشحن)[cite: 37]
        $table->timestamps();
    });
}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wallet_transactions');
    }
};
