<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            if (!Schema::hasColumn('stations', 'facilities')) {
                $table->text('facilities')->nullable()->after('working_hours');
            }
            if (!Schema::hasColumn('stations', 'contact_info')) {
                $table->string('contact_info')->nullable()->after('facilities');
            }
        });

        Schema::table('chargers', function (Blueprint $table) {
            if (!Schema::hasColumn('chargers', 'manufacturer')) {
                $table->string('manufacturer')->nullable()->after('code');
            }
            if (!Schema::hasColumn('chargers', 'model')) {
                $table->string('model')->nullable()->after('manufacturer');
            }
            if (!Schema::hasColumn('chargers', 'serial_number')) {
                $table->string('serial_number')->nullable()->after('model');
            }
            if (!Schema::hasColumn('chargers', 'firmware_version')) {
                $table->string('firmware_version')->nullable()->after('serial_number');
            }
        });

        Schema::table('reports', function (Blueprint $table) {
            if (!Schema::hasColumn('reports', 'assigned_to')) {
                $table->foreignId('assigned_to')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('reports', 'station_id')) {
                $table->foreignId('station_id')->nullable()->after('assigned_to')->constrained('stations')->nullOnDelete();
            }
            if (!Schema::hasColumn('reports', 'session_id')) {
                $table->foreignId('session_id')->nullable()->after('station_id')->constrained('charging_sessions')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            if (Schema::hasColumn('reports', 'session_id')) {
                $table->dropConstrainedForeignId('session_id');
            }
            if (Schema::hasColumn('reports', 'station_id')) {
                $table->dropConstrainedForeignId('station_id');
            }
            if (Schema::hasColumn('reports', 'assigned_to')) {
                $table->dropConstrainedForeignId('assigned_to');
            }
        });

        Schema::table('chargers', function (Blueprint $table) {
            $cols = array_filter(
                ['manufacturer', 'model', 'serial_number', 'firmware_version'],
                fn ($c) => Schema::hasColumn('chargers', $c)
            );
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('stations', function (Blueprint $table) {
            $cols = array_filter(
                ['facilities', 'contact_info'],
                fn ($c) => Schema::hasColumn('stations', $c)
            );
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
