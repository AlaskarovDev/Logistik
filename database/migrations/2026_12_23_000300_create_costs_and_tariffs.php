<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tariffs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('zone_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('region_id')->nullable()->constrained()->cascadeOnDelete();
            $table->decimal('base_fee', 12, 2)->default(0);
            $table->decimal('per_kg', 12, 4)->default(0);
            $table->decimal('per_m3', 12, 2)->default(0);
            $table->decimal('per_pallet', 12, 2)->default(0);
            $table->decimal('cold_surcharge_pct', 5, 2)->default(0);
            $table->decimal('min_fee', 12, 2)->nullable();
            $table->decimal('free_from_amount', 14, 2)->nullable(); // goods value that makes delivery free
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('trip_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->decimal('amount', 12, 2);
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('delivery_fee', 12, 2)->nullable();
            $table->boolean('delivery_fee_manual')->default(false);
            $table->foreignId('tariff_id')->nullable()->constrained()->nullOnDelete();
        });
        Schema::table('trips', function (Blueprint $table) {
            $table->json('economics')->nullable(); // costs and income frozen when the trip is closed
        });
        Schema::table('drivers', function (Blueprint $table) {
            $table->decimal('pay_per_trip', 10, 2)->nullable();
            $table->decimal('pay_per_stop', 10, 2)->nullable();
            $table->decimal('pay_per_km', 10, 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('drivers', fn (Blueprint $t) => $t->dropColumn(['pay_per_trip', 'pay_per_stop', 'pay_per_km']));
        Schema::table('trips', fn (Blueprint $t) => $t->dropColumn('economics'));
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tariff_id');
            $table->dropColumn(['delivery_fee', 'delivery_fee_manual']);
        });
        Schema::dropIfExists('trip_expenses');
        Schema::dropIfExists('tariffs');
    }
};
