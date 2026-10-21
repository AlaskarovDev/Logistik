<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntegrationLog extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    public function apiClient(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class);
    }

    /** @param  array<string, mixed>  $attributes */
    public static function record(array $attributes): void
    {
        if (isset($attributes['payload'])) {
            $json = json_encode($attributes['payload'], JSON_UNESCAPED_UNICODE);
            if ($json !== false && strlen($json) > 16000) {
                $attributes['payload'] = ['_truncated' => true, 'preview' => mb_substr($json, 0, 16000)];
            }
        }

        static::query()->create($attributes);
    }
}
