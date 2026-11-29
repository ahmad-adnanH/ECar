<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('charging_sessions', function (Blueprint $table) {
            if (!Schema::hasColumn('charging_sessions', 'price_per_kwh')) {
                $table->decimal('price_per_kwh', 10, 2)->nullable()->after('actual_power_kw');
            }
        });

        Schema::table('reservations', function (Blueprint $table) {
            if (!Schema::hasColumn('reservations', 'reminder_sent_at')) {
                $table->timestamp('reminder_sent_at')->nullable()->after('status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('charging_sessions', function (Blueprint $table) {
            if (Schema::hasColumn('charging_sessions', 'price_per_kwh')) {
                $table->dropColumn('price_per_kwh');
            }
        });

        Schema::table('reservations', function (Blueprint $table) {
            if (Schema::hasColumn('reservations', 'reminder_sent_at')) {
                $table->dropColumn('reminder_sent_at');
            }
        });
    }
};
