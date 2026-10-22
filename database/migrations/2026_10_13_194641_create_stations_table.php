<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stations', function (Blueprint $table) {
            $table->id();
            $table->string('name'); //[cite: 37]
            $table->text('description')->nullable(); //[cite: 37]
            $table->string('address'); //[cite: 37]
            $table->string('city'); //[cite: 37]
            $table->decimal('latitude', 10, 8)->nullable(); // لعرض الموقع على Google Maps[cite: 37]
            $table->decimal('longitude', 11, 8)->nullable(); //[cite: 37]
            $table->string('working_hours')->nullable(); //[cite: 37]
            $table->string('contact_information')->nullable(); //[cite: 37]
            $table->enum('status', ['Active', 'Inactive', 'Maintenance'])->default('Active'); // حالات المحطة[cite: 37]
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stations');
    }
};
