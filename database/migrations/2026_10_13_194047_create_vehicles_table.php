<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
{
    Schema::create('vehicles', function (Blueprint $table) {
        $table->id();
        $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
        $table->string('manufacturer');
        $table->string('model');
        $table->integer('year');
        $table->decimal('battery_capacity', 8, 2);
        $table->decimal('ac_max', 8, 2)->nullable();
        $table->decimal('dc_max', 8, 2)->nullable();
        $table->string('connectors'); 
        $table->timestamps();
    });
}

    public function down(): void
    {
        Schema::dropIfExists('vehicles');
    }
};
