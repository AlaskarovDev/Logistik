<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProofOfDelivery extends Model
{
    use BelongsToTenant;

    protected $table = 'proofs_of_delivery';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'photo_paths' => 'array',
            'order_ids' => 'array',
            'lat' => 'float',
            'lng' => 'float',
            'outside_geofence' => 'boolean',
            'occurred_at' => 'datetime',
        ];
    }

    public function stop(): BelongsTo
    {
        return $this->belongsTo(TripStop::class, 'trip_stop_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }
}
