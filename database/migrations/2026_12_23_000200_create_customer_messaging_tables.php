<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messaging_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('driver', 30);
            $table->text('settings'); // encrypted
            $table->unsignedSmallInteger('sort')->default(10);
            $table->boolean('is_active')->default(true);
            $table->string('last_status', 20)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('messaging_channel_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('trip_stop_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event', 20);
            $table->string('phone', 32);
            $table->text('body');
            $table->string('status', 20)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('provider_id', 120)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['trip_stop_id', 'event']); // one message per stop and event
            $table->index(['tenant_id', 'created_at']);
            $table->index(['status', 'next_attempt_at']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('notify_delivery')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('notify_delivery'));
        Schema::dropIfExists('customer_messages');
        Schema::dropIfExists('messaging_channels');
    }
};
