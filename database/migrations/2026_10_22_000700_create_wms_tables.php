<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('barcode', 64)->nullable();
            $table->string('type', 20)->default('storage');
            $table->string('zone', 20)->nullable();
            $table->string('aisle', 10)->nullable();
            $table->string('rack', 10)->nullable();
            $table->string('level', 10)->nullable();
            $table->string('bin', 10)->nullable();
            $table->unsignedInteger('walk_sequence')->default(0);
            $table->decimal('max_weight_kg', 10, 2)->nullable();
            $table->boolean('is_pickable')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['warehouse_id', 'code']);
            $table->index(['tenant_id', 'barcode']);
            $table->index(['warehouse_id', 'type', 'walk_sequence']);
        });

        // Fixed pick faces with replenishment limits.
        Schema::create('location_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->decimal('min_qty', 14, 3)->default(0);
            $table->decimal('max_qty', 14, 3)->default(0);
            $table->timestamps();
            $table->unique(['location_id', 'item_id']);
        });

        Schema::create('lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->string('lot_no', 60);
            $table->date('expiry_date')->nullable();
            $table->date('production_date')->nullable();
            $table->timestamps();
            $table->unique(['item_id', 'lot_no']);
            $table->index(['tenant_id', 'expiry_date']);
        });

        Schema::create('stock_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lot_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('available');
            $table->decimal('quantity', 14, 3)->default(0);
            $table->decimal('reserved_qty', 14, 3)->default(0);
            $table->timestamps();
            $table->index(['tenant_id', 'item_id', 'warehouse_id']);
            $table->index(['location_id', 'item_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lot_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('from_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->foreignId('to_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->string('type', 20);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->nullableMorphs('reference');
            $table->foreignId('reason_id')->nullable()->constrained('reasons')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'item_id', 'created_at']);
            $table->index(['tenant_id', 'type', 'created_at']);
        });

        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('number', 40);
            $table->string('source', 40)->default('manual');
            $table->string('external_id', 100)->nullable();
            $table->string('supplier_name')->nullable();
            $table->string('supplier_document', 60)->nullable();
            $table->date('expected_at')->nullable();
            $table->string('status', 20)->default('expected');
            $table->boolean('blind')->default(false);
            $table->text('notes')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'source', 'external_id']);
        });

        Schema::create('receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('receipt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->decimal('expected_qty', 14, 3)->default(0);
            $table->decimal('received_qty', 14, 3)->default(0);
            $table->decimal('damaged_qty', 14, 3)->default(0);
            $table->string('lot_no', 60)->nullable();
            $table->date('expiry_date')->nullable();
            $table->timestamps();
        });

        Schema::create('pick_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('trip_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('staging_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('number', 40);
            $table->string('status', 20)->default('open');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('picked_at')->nullable();
            $table->timestamp('loaded_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
        });

        Schema::create('warehouse_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('status', 20)->default('open');
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lot_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('from_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->foreignId('to_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->decimal('done_qty', 14, 3)->default(0);
            $table->foreignId('pick_list_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('order_line_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('receipt_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('sequence')->default(0);
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->uuid('client_uuid')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'warehouse_id', 'type', 'status']);
            $table->index(['pick_list_id', 'sequence']);
        });

        Schema::create('count_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->string('number', 40);
            $table->string('status', 20)->default('open');
            $table->boolean('blind')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
        });

        Schema::create('count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('count_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lot_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('expected_qty', 14, 3)->default(0);
            $table->decimal('counted_qty', 14, 3)->nullable();
            $table->foreignId('counted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('counted_at')->nullable();
            $table->timestamps();
            $table->index(['count_session_id', 'location_id']);
        });
    }

    public function down(): void
    {
        foreach (['count_lines', 'count_sessions', 'warehouse_tasks', 'pick_lists', 'receipt_lines', 'receipts', 'stock_movements', 'stock_levels', 'lots', 'location_items', 'locations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
