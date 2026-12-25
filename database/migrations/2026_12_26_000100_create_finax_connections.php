<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per tenant: it carries the pending pairing code and the current link.
        Schema::create('finax_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('cid', 40)->nullable()->unique();
            $table->string('code_hash', 64)->nullable()->unique(); // sha256
            $table->timestamp('code_expires_at')->nullable();
            $table->text('sso_secret')->nullable();  // encrypted
            $table->text('hook_secret')->nullable(); // encrypted
            $table->string('finax_url')->nullable();
            $table->string('firm', 190)->nullable();
            $table->string('voen', 32)->nullable();
            $table->foreignId('api_client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('webhook_endpoint_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('linked_at')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('finax_user_id')->nullable();
            $table->boolean('finax_managed')->default(false);      // created by SSO, Finax owns name, e-mail and role
            $table->timestamp('finax_disabled_at')->nullable();    // switched off by the user sync, not by an admin here
            $table->unique(['tenant_id', 'finax_user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'finax_user_id']);
            $table->dropColumn(['finax_user_id', 'finax_managed', 'finax_disabled_at']);
        });
        Schema::dropIfExists('finax_connections');
    }
};
