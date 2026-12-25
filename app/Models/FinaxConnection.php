<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The link between a company and its Finax firm (at most one per tenant).
 * Secrets are encrypted and never leave the server after pairing. Changes are
 * audited explicitly by FinaxLinkService, so nothing secret reaches the log.
 */
class FinaxConnection extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    protected $hidden = ['code_hash', 'sso_secret', 'hook_secret'];

    protected $attributes = ['is_active' => false];

    protected function casts(): array
    {
        return [
            'sso_secret' => 'encrypted',
            'hook_secret' => 'encrypted',
            'code_expires_at' => 'datetime',
            'linked_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function apiClient(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class);
    }

    public function webhookEndpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class);
    }

    public function hasPendingCode(): bool
    {
        return $this->code_hash !== null && $this->code_expires_at?->isFuture();
    }
}
