<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
        });
        Schema::table('pick_lists', function (Blueprint $table) {
            $table->foreignId('wave_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::create('packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('serial'); // running number behind the SSCC
            $table->string('sscc', 18);
            $table->string('type', 10)->default('box');
            $table->unsignedSmallInteger('no');
            $table->decimal('weight_kg', 10, 2)->nullable();
            $table->json('contents')->nullable();
            $table->timestamp('loaded_at')->nullable();
            $table->foreignId('loaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'serial']);
            $table->unique(['tenant_id', 'sscc']);
            $table->unique(['order_id', 'no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('packages');
        Schema::table('pick_lists', fn (Blueprint $t) => $t->dropConstrainedForeignId('wave_id'));
        Schema::dropIfExists('waves');
    }
};
