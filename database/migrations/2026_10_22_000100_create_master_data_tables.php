<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('source', 40)->default('manual');
            $table->string('external_id', 100)->nullable();
            $table->string('code', 50);
            $table->string('name');
            $table->string('type', 30)->default('distribution');
            $table->string('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('manager_name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'source', 'external_id']);
        });

        Schema::create('zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->string('color', 9)->default('#0ea5e9');
            $table->json('polygon')->nullable();
            $table->json('delivery_days')->nullable();
            $table->integer('priority')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('source', 40)->default('manual');
            $table->string('external_id', 100)->nullable();
            $table->string('code', 50);
            $table->string('name');
            $table->string('legal_name')->nullable();
            $table->string('tax_id', 32)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('contact_person')->nullable();
            $table->string('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('district', 100)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->foreignId('zone_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('zone_locked')->default(false);
            $table->json('delivery_days')->nullable();
            $table->time('window_from')->nullable();
            $table->time('window_to')->nullable();
            $table->unsignedSmallInteger('service_minutes')->default(10);
            $table->string('payment_terms', 20)->default('cash');
            $table->decimal('credit_limit', 14, 2)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'source', 'external_id']);
            $table->index(['tenant_id', 'updated_at']);
        });

        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('source', 40)->default('manual');
            $table->string('external_id', 100)->nullable();
            $table->string('sku', 80);
            $table->string('name');
            $table->string('barcode', 64)->nullable();
            $table->string('category', 120)->nullable();
            $table->string('brand', 120)->nullable();
            $table->string('unit', 20)->default('ədəd');
            $table->decimal('weight_kg', 12, 3)->default(0);
            $table->decimal('volume_m3', 12, 6)->default(0);
            $table->decimal('price', 14, 4)->nullable();
            $table->decimal('vat_rate', 5, 2)->nullable();
            $table->boolean('track_lots')->default(false);
            $table->boolean('track_expiry')->default(false);
            $table->boolean('track_serials')->default(false);
            $table->unsignedInteger('shelf_life_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'sku']);
            $table->index(['tenant_id', 'barcode']);
            $table->index(['tenant_id', 'source', 'external_id']);
        });

        Schema::create('item_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->string('unit', 20);
            $table->decimal('factor', 14, 6)->default(1);
            $table->string('barcode', 64)->nullable();
            $table->decimal('weight_kg', 12, 3)->nullable();
            $table->decimal('volume_m3', 12, 6)->nullable();
            $table->timestamps();
            $table->unique(['item_id', 'unit']);
            $table->index(['tenant_id', 'barcode']);
        });

        Schema::create('reasons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->string('code', 30);
            $table->string('name');
            $table->boolean('requires_photo')->default(false);
            $table->boolean('requires_note')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'kind', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reasons');
        Schema::dropIfExists('item_units');
        Schema::dropIfExists('items');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('zones');
        Schema::dropIfExists('warehouses');
    }
};
