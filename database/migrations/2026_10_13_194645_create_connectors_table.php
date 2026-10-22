<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connectors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('charger_id')->constrained('chargers')->onDelete('cascade'); // ربط المقبس بالشاحن[cite: 37]
            $table->enum('type', ['Type 2', 'CCS2', 'CHAdeMO']); // أنواع المقابس المعتمدة[cite: 39]
            $table->integer('max_power_kw'); // الحد الأعلى المعتمد للمقبس[cite: 39]
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connectors');
    }
};
