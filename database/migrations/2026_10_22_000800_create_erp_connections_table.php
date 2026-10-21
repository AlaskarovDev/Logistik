<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('driver', 30);
            $table->string('source', 40);
            $table->text('settings');
            $table->json('sync_entities')->nullable();
            $table->unsignedSmallInteger('interval_minutes')->default(15);
            $table->boolean('push_results')->default(false);
            $table->boolean('is_active')->default(true);
            $table->json('cursors')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->string('last_status', 20)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'source']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('erp_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('erp_synced_at'));
        Schema::dropIfExists('erp_connections');
    }
};
