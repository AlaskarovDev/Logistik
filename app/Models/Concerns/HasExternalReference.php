<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Records that originate in an external system (ERP, Excel, ...) carry the
 * pair (source, external_id), which is the idempotent key for upserts.
 */
trait HasExternalReference
{
    public function scopeFromSource(Builder $query, string $source, string $externalId): Builder
    {
        return $query->where('source', $source)->where('external_id', $externalId);
    }
}
