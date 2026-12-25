<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_absences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $table->string('source', 40)->default('manual');
            $table->date('date_from');
            $table->date('date_to');
            $table->string('label', 120)->nullable();
            $table->timestamps();
            $table->index(['driver_id', 'date_from', 'date_to']);
        });

        // When the state last changed, in milliseconds: receivers of webhooks order events by it.
        Schema::table('orders', fn (Blueprint $table) => $table->unsignedBigInteger('state_at_ms')->nullable());
        Schema::table('trips', fn (Blueprint $table) => $table->unsignedBigInteger('state_at_ms')->nullable());

        Schema::table('fuel_logs', fn (Blueprint $table) => $table->foreignId('trip_id')->nullable()->index()->constrained()->nullOnDelete());
        Schema::table('proofs_of_delivery', fn (Blueprint $table) => $table->index('trip_stop_id'));
    }

    public function down(): void
    {
        Schema::table('proofs_of_delivery', fn (Blueprint $table) => $table->dropIndex(['trip_stop_id']));
        Schema::table('fuel_logs', function (Blueprint $table) {
            $table->dropForeign(['trip_id']);
            $table->dropIndex(['trip_id']);
            $table->dropColumn('trip_id');
        });
        Schema::table('trips', fn (Blueprint $table) => $table->dropColumn('state_at_ms'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('state_at_ms'));
        Schema::dropIfExists('driver_absences');
    }
};
