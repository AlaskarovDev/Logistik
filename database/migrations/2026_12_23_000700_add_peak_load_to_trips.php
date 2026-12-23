<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The fullest moment of the trip; null on trips planned before this column.
        Schema::table('trips', function (Blueprint $table) {
            $table->decimal('peak_weight_kg', 12, 3)->nullable();
            $table->decimal('peak_volume_m3', 12, 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('trips', fn (Blueprint $table) => $table->dropColumn(['peak_weight_kg', 'peak_volume_m3']));
    }
};
