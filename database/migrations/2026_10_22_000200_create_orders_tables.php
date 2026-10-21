<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('source', 40)->default('manual');
            $table->string('external_id', 100)->nullable();
            $table->string('number', 60);
            $table->string('type', 20)->default('delivery');
            $table->string('status', 30)->default('new');
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('zone_id')->nullable()->constrained()->nullOnDelete();
            $table->date('order_date')->nullable();
            $table->date('delivery_date')->nullable();
            $table->time('window_from')->nullable();
            $table->time('window_to')->nullable();
            $table->smallInteger('priority')->default(0);
            $table->string('payment_method', 20)->default('credit');
            $table->decimal('cod_amount', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->string('currency', 3)->default('AZN');
            $table->decimal('total_qty', 14, 3)->default(0);
            $table->decimal('total_weight_kg', 12, 3)->default(0);
            $table->decimal('total_volume_m3', 12, 6)->default(0);
            $table->string('ship_to_name')->nullable();
            $table->string('ship_to_address')->nullable();
            $table->string('ship_to_phone', 32)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('trip_id')->nullable()->index();
            $table->unsignedBigInteger('trip_stop_id')->nullable()->index();
            $table->timestamp('delivered_at')->nullable();
            $table->foreignId('failed_reason_id')->nullable()->constrained('reasons')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'source', 'external_id']);
            $table->index(['tenant_id', 'status', 'delivery_date']);
            $table->index(['tenant_id', 'updated_at']);
        });

        Schema::create('order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('line_no')->default(1);
            $table->string('external_line_id', 100)->nullable();
            $table->foreignId('item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sku', 80)->nullable();
            $table->string('name');
            $table->string('unit', 20)->default('ədəd');
            $table->decimal('unit_factor', 14, 6)->default(1);
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_price', 14, 4)->default(0);
            $table->decimal('discount', 14, 2)->default(0);
            $table->decimal('amount', 14, 2)->default(0);
            $table->decimal('weight_kg', 12, 3)->default(0);
            $table->decimal('volume_m3', 12, 6)->default(0);
            $table->decimal('picked_qty', 14, 3)->nullable();
            $table->decimal('delivered_qty', 14, 3)->nullable();
            $table->decimal('returned_qty', 14, 3)->nullable();
            $table->foreignId('reason_id')->nullable()->constrained('reasons')->nullOnDelete();
            $table->string('lot_no', 60)->nullable();
            $table->timestamps();
            $table->index(['order_id', 'line_no']);
        });

        Schema::create('order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->string('channel', 20)->default('web');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('reason_id')->nullable()->constrained('reasons')->nullOnDelete();
            $table->text('note')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['order_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_events');
        Schema::dropIfExists('order_lines');
        Schema::dropIfExists('orders');
    }
};
