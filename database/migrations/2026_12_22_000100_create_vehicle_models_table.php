<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A real photo per vehicle model (brand + model) and where its cargo space and axles are on it.
        Schema::create('vehicle_models', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('brand', 60);
            $table->string('model', 60);
            $table->string('kind', 10)->default('rigid');
            $table->string('photo_path')->nullable();
            $table->json('marking')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'brand', 'model']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_models');
    }
};
