<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Per-driver switches for the mobile app: vehicle inspection and GPS tracking. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            $table->boolean('require_inspection')->default(true)->after('enforce_sequence');
            $table->boolean('track_location')->default(true)->after('require_inspection');
        });
    }

    public function down(): void
    {
        Schema::table('drivers', fn (Blueprint $table) => $table->dropColumn(['require_inspection', 'track_location']));
    }
};
