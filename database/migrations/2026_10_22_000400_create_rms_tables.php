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
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('source', 40)->default('manual');
            $table->string('external_id', 100)->nullable();
            $table->string('plate', 20);
            $table->string('name')->nullable();
            $table->string('type', 30)->default('van');
            $table->string('brand', 60)->nullable();
            $table->string('model', 60)->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('capacity_kg', 10, 2)->default(0);
            $table->decimal('capacity_m3', 10, 3)->default(0);
            $table->unsignedSmallInteger('capacity_pallets')->nullable();
            $table->boolean('is_refrigerated')->default(false);
            $table->string('fuel_type', 20)->nullable();
            $table->decimal('fuel_norm_l100', 6, 2)->nullable();
            $table->decimal('cost_per_km', 8, 3)->nullable();
            $table->unsignedInteger('odometer_km')->nullable();
            $table->date('insurance_expires_at')->nullable();
            $table->date('inspection_expires_at')->nullable();
            $table->string('gps_tracker_id', 60)->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'plate']);
        });

        Schema::create('drivers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('source', 40)->default('manual');
            $table->string('external_id', 100)->nullable();
            $table->string('code', 50);
            $table->string('name');
            $table->string('phone', 32)->nullable();
            $table->string('license_no', 40)->nullable();
            $table->string('license_categories', 20)->nullable();
            $table->date('license_expires_at')->nullable();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('default_vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->time('shift_start')->default('08:00');
            $table->time('shift_end')->default('19:00');
            $table->boolean('can_collect_cash')->default(true);
            $table->boolean('allow_remote_delivery')->default(false);
            $table->boolean('enforce_sequence')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('trips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('number', 40);
            $table->string('status', 20)->default('draft');
            $table->date('planned_date');
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('planned_start_at')->nullable();
            $table->timestamp('planned_end_at')->nullable();
            $table->unsignedInteger('planned_distance_m')->default(0);
            $table->unsignedInteger('planned_duration_s')->default(0);
            $table->unsignedSmallInteger('stops_count')->default(0);
            $table->unsignedInteger('orders_count')->default(0);
            $table->decimal('total_weight_kg', 12, 3)->default(0);
            $table->decimal('total_volume_m3', 12, 6)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->decimal('cod_amount', 14, 2)->default(0);
            $table->json('route_geometry')->nullable();
            $table->string('optimizer', 20)->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('start_odometer_km')->nullable();
            $table->unsignedInteger('end_odometer_km')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'planned_date', 'status']);
            $table->index(['driver_id', 'planned_date']);
        });

        Schema::create('trip_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('service_minutes')->default(10);
            $table->time('window_from')->nullable();
            $table->time('window_to')->nullable();
            $table->unsignedInteger('distance_from_prev_m')->default(0);
            $table->unsignedInteger('duration_from_prev_s')->default(0);
            $table->timestamp('planned_arrival_at')->nullable();
            $table->timestamp('eta_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->decimal('arrival_lat', 10, 7)->nullable();
            $table->decimal('arrival_lng', 10, 7)->nullable();
            $table->unsignedInteger('arrival_distance_m')->nullable();
            $table->string('tracking_token', 40)->nullable()->unique();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['trip_id', 'sequence']);
        });

        Schema::create('gps_pings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trip_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->float('accuracy_m')->nullable();
            $table->float('speed_kmh')->nullable();
            $table->float('heading')->nullable();
            $table->unsignedTinyInteger('battery')->nullable();
            $table->boolean('is_mock')->default(false);
            $table->timestamp('recorded_at');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['driver_id', 'recorded_at']);
            $table->index(['tenant_id', 'recorded_at']);
        });

        Schema::table('drivers', function (Blueprint $table) {
            $table->decimal('last_lat', 10, 7)->nullable();
            $table->decimal('last_lng', 10, 7)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedTinyInteger('last_battery')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gps_pings');
        Schema::dropIfExists('trip_stops');
        Schema::dropIfExists('trips');
        Schema::dropIfExists('drivers');
        Schema::dropIfExists('vehicles');
    }
};
