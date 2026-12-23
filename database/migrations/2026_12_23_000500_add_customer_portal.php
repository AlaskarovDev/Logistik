<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('portal_token_hash', 64)->nullable()->unique(); // lookup
            $table->text('portal_token')->nullable();                      // encrypted, to show the link again
            $table->timestamp('portal_last_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['portal_token_hash']);
            $table->dropColumn(['portal_token_hash', 'portal_token', 'portal_last_seen_at']);
        });
    }
};
