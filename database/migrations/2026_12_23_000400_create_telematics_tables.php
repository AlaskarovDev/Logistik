<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tracker_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('driver', 30);
            $table->text('settings'); // encrypted
            $table->unsignedSmallInteger('interval_minutes')->default(2);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_sync_at')->nullable();
            $table->string('last_status', 20)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('vehicle_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trip_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->decimal('speed_kmh', 6, 1)->nullable();
            $table->unsignedSmallInteger('heading')->nullable();
            $table->decimal('temp_c', 5, 1)->nullable();
            $table->timestamp('recorded_at');
            $table->timestamp('created_at')->nullable();
            $table->unique(['vehicle_id', 'recorded_at']); // trackers resend
            $table->index('recorded_at');
            $table->index('trip_id');
        });

        Schema::table('vehicles', function (Blueprint $table) {
            $table->decimal('last_lat', 10, 7)->nullable();
            $table->decimal('last_lng', 10, 7)->nullable();
            $table->decimal('last_speed_kmh', 6, 1)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->decimal('last_temp_c', 5, 1)->nullable();
            $table->timestamp('last_temp_at')->nullable();
            $table->decimal('temp_min_c', 5, 1)->nullable();
            $table->decimal('temp_max_c', 5, 1)->nullable();
            $table->timestamp('temp_breach_since')->nullable();
            $table->timestamp('temp_alerted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', fn (Blueprint $t) => $t->dropColumn(['last_lat', 'last_lng', 'last_speed_kmh', 'last_seen_at', 'last_temp_c',
            'last_temp_at', 'temp_min_c', 'temp_max_c', 'temp_breach_since', 'temp_alerted_at']));
        Schema::dropIfExists('vehicle_positions');
        Schema::dropIfExists('tracker_connections');
    }
};
