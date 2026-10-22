<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manual RMS grouping (ported from the legacy portal): sales regions,
 * waybill / box / salesman data on orders, trip print tracking, removed
 * order log, and zones built from administrative units with driver /
 * vehicle assignments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 120);
            $table->string('color', 9)->default('#2563eb');
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('region_user', function (Blueprint $table) {
            $table->foreignId('region_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_default')->default(false);
            $table->primary(['region_id', 'user_id']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->foreignId('region_id')->nullable()->after('zone_id')->constrained()->nullOnDelete();
            $table->string('salesman_code', 50)->nullable()->after('region_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('region_id')->nullable()->after('zone_id')->constrained()->nullOnDelete();
            $table->string('waybill_no', 60)->nullable()->after('number');
            $table->string('salesman_code', 50)->nullable()->after('waybill_no');
            $table->decimal('total_boxes', 12, 2)->default(0)->after('total_volume_m3');
            $table->index(['tenant_id', 'waybill_no']);
        });

        Schema::table('order_lines', function (Blueprint $table) {
            $table->decimal('boxes', 12, 2)->default(0)->after('volume_m3');
        });

        Schema::table('vehicles', function (Blueprint $table) {
            $table->foreignId('region_id')->nullable()->after('warehouse_id')->constrained()->nullOnDelete();
        });

        Schema::table('drivers', function (Blueprint $table) {
            $table->foreignId('region_id')->nullable()->after('warehouse_id')->constrained()->nullOnDelete();
        });

        Schema::table('trips', function (Blueprint $table) {
            $table->foreignId('region_id')->nullable()->after('warehouse_id')->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('reys_no')->default(1)->after('planned_date');
            $table->unsignedSmallInteger('returns_count')->default(0)->after('orders_count');
            $table->decimal('total_boxes', 12, 2)->default(0)->after('total_volume_m3');
            $table->unsignedSmallInteger('print_count')->default(0);
            $table->timestamp('last_printed_at')->nullable();
        });

        Schema::create('trip_removed_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('order_number', 60);
            $table->string('order_type', 20);
            $table->string('waybill_no', 60)->nullable();
            $table->string('customer_name')->nullable();
            $table->string('trip_status', 20);
            $table->string('note', 500)->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['tenant_id', 'trip_id']);
        });

        Schema::table('zones', function (Blueprint $table) {
            $table->string('city_osm_id', 30)->nullable()->after('warehouse_id');
            $table->string('city_name', 120)->nullable()->after('city_osm_id');
            $table->string('mode', 10)->default('draw')->after('city_name');
            $table->json('units')->nullable()->after('polygon');
            $table->string('note', 500)->nullable();
        });

        Schema::create('zone_driver', function (Blueprint $table) {
            $table->foreignId('zone_id')->constrained()->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $table->primary(['zone_id', 'driver_id']);
        });

        Schema::create('zone_vehicle', function (Blueprint $table) {
            $table->foreignId('zone_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->primary(['zone_id', 'vehicle_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zone_vehicle');
        Schema::dropIfExists('zone_driver');
        Schema::table('zones', fn (Blueprint $t) => $t->dropColumn(['city_osm_id', 'city_name', 'mode', 'units', 'note']));
        Schema::dropIfExists('trip_removed_orders');
        Schema::table('trips', function (Blueprint $t) {
            $t->dropConstrainedForeignId('region_id');
            $t->dropColumn(['reys_no', 'returns_count', 'total_boxes', 'print_count', 'last_printed_at']);
        });
        Schema::table('drivers', fn (Blueprint $t) => $t->dropConstrainedForeignId('region_id'));
        Schema::table('vehicles', fn (Blueprint $t) => $t->dropConstrainedForeignId('region_id'));
        Schema::table('orders', function (Blueprint $t) {
            $t->dropIndex(['tenant_id', 'waybill_no']);
            $t->dropConstrainedForeignId('region_id');
            $t->dropColumn(['waybill_no', 'salesman_code', 'total_boxes']);
        });
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropColumn('boxes'));
        Schema::table('customers', function (Blueprint $t) {
            $t->dropConstrainedForeignId('region_id');
            $t->dropColumn('salesman_code');
        });
        Schema::dropIfExists('region_user');
        Schema::dropIfExists('regions');
    }
};
