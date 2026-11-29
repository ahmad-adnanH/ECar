<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. جدول المحافظ (Wallets)
        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->decimal('balance', 12, 2)->default(0);
            $table->timestamps();
        });

        // 2. جدول حركات المحفظة (Wallet Transactions)
        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_id')->constrained('wallets')->cascadeOnDelete();
            $table->string('type', 50); // Deposit, Charging Payment, Refund, ManagerAllocationDeduct
            $table->decimal('amount', 12, 2);
            $table->decimal('balance_after', 12, 2);
            $table->string('reference')->nullable();
            $table->timestamps();
        });

        // 3. جدول المدفوعات (Payments)
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('session_id')->constrained('charging_sessions')->cascadeOnDelete();
            $table->decimal('energy_cost', 12, 2)->default(0);
            $table->decimal('overstay_fee', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('payment_method', 50)->nullable(); // Wallet, Cash, Stripe
            $table->string('status')->default('Pending'); // Pending, Paid, Failed
            $table->string('transaction_reference')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        // 4. جدول توكنات أجهزة الإشعارات (Device Tokens)
        Schema::create('device_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('token');
            $table->string('device_type')->nullable();
            $table->timestamps();
        });

        // 5. جدول الإشعارات (Notifications)
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title');
            $table->text('body');
            $table->string('type', 50)->nullable()->default('General');
            $table->boolean('is_read')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        // 6. جدول المحطات المفضلة (Favorites)
        Schema::create('favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('station_id')->constrained('stations')->cascadeOnDelete();
            $table->timestamps();
        });

        // 7. جدول التقييمات (Reviews)
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('station_id')->constrained('stations')->cascadeOnDelete();
            $table->unsignedTinyInteger('rating'); // 1 to 5
            $table->text('comment')->nullable();
            $table->timestamps();
        });

        // 8. جدول البلاغات وتذاكر الدعم (Reports / Support Tickets)
        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('category', 100)->default('General'); // Charger Problem, Payment Problem, etc.
            $table->string('subject')->nullable();
            $table->text('message');
            $table->text('admin_reply')->nullable();
            $table->string('status')->default('pending'); // pending, replied, closed
            $table->timestamps();
        });

        // 9. جدول إعدادات التسعير وغرامة التأخير (Pricing)
        Schema::create('pricing', function (Blueprint $table) {
            $table->id();
            $table->decimal('ac_price_syp', 10, 2)->default(2500);
            $table->decimal('dc_price_syp', 10, 2)->default(4000);
            $table->decimal('overstay_fee_syp', 10, 2)->default(5000);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing');
        Schema::dropIfExists('reports');
        Schema::dropIfExists('reviews');
        Schema::dropIfExists('favorites');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('device_tokens');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('wallets');
    }
};
