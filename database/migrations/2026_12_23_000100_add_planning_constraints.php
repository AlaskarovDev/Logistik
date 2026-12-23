<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->boolean('requires_cold')->default(false);
            $table->decimal('qty_per_pallet', 12, 3)->nullable(); // base units on a full pallet
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('total_pallets', 8, 2)->default(0);
            $table->boolean('requires_cold')->default(false);
            $table->string('sync_hash', 64)->nullable(); // last ERP copy, to skip unchanged re-reads
        });
        Schema::table('trips', function (Blueprint $table) {
            $table->decimal('total_pallets', 8, 2)->default(0);
        });
        Schema::table('drivers', function (Blueprint $table) {
            $table->time('break_from')->nullable();
            $table->time('break_to')->nullable();
            $table->unsignedSmallInteger('break_minutes')->nullable();
            $table->boolean('last_is_mock')->default(false); // last position came from a fake-GPS app
        });
    }

    public function down(): void
    {
        Schema::table('items', fn (Blueprint $t) => $t->dropColumn(['requires_cold', 'qty_per_pallet']));
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['total_pallets', 'requires_cold', 'sync_hash']));
        Schema::table('trips', fn (Blueprint $t) => $t->dropColumn('total_pallets'));
        Schema::table('drivers', fn (Blueprint $t) => $t->dropColumn(['break_from', 'break_to', 'break_minutes', 'last_is_mock']));
    }
};
