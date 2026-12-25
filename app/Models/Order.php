<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Models\Concerns\HasExternalReference;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use BelongsToTenant, HasExternalReference, SoftDeletes;

    protected $guarded = ['id', 'status'];

    protected $attributes = [
        'status' => 'new', 'type' => 'delivery', 'source' => 'manual', 'payment_method' => 'credit',
        'priority' => 0, 'cod_amount' => 0, 'total_amount' => 0, 'total_qty' => 0,
        'total_weight_kg' => 0, 'total_volume_m3' => 0, 'currency' => 'AZN',
        'delivery_fee_manual' => false,
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'type' => OrderType::class,
            'payment_method' => PaymentMethod::class,
            'order_date' => 'date',
            'delivery_date' => 'date',
            'cod_amount' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'delivery_fee_manual' => 'boolean',
            'total_amount' => 'decimal:2',
            'total_qty' => 'float',
            'total_weight_kg' => 'float',
            'total_volume_m3' => 'float',
            'total_boxes' => 'float',
            'total_pallets' => 'float',
            'requires_cold' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
            'delivered_at' => 'datetime',
            'state_at_ms' => 'integer',
            'meta' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->orderBy('line_no');
    }

    public function packages(): HasMany
    {
        return $this->hasMany(\App\Models\Wms\Package::class)->orderBy('no');
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderByDesc('id');
    }

    public function tariff(): BelongsTo
    {
        return $this->belongsTo(Tariff::class);
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function tripStop(): BelongsTo
    {
        return $this->belongsTo(TripStop::class);
    }

    public function failedReason(): BelongsTo
    {
        return $this->belongsTo(Reason::class, 'failed_reason_id');
    }

    public function scopeStatus(Builder $query, OrderStatus ...$statuses): Builder
    {
        return $query->whereIn('status', array_map(fn ($s) => $s->value, $statuses));
    }

    /** Delivery coordinates: the order's own point, else the customer's. */
    public function point(): ?array
    {
        if ($this->lat !== null && $this->lng !== null) {
            return [$this->lat, $this->lng];
        }

        return $this->customer?->hasLocation() ? [$this->customer->lat, $this->customer->lng] : null;
    }

    public function recalculateTotals(): void
    {
        $lines = $this->lines()->with('item')->get();
        $this->total_qty = round($lines->sum('quantity'), 3);
        $this->total_weight_kg = round($lines->sum('weight_kg'), 3);
        $this->total_volume_m3 = round($lines->sum('volume_m3'), 6);
        $this->total_amount = round($lines->sum('amount'), 2);
        $this->total_boxes = round($lines->sum('boxes'), 2);
        $this->total_pallets = round($lines->sum(fn (OrderLine $l) => $l->item?->qty_per_pallet > 0 ? $l->baseQuantity() / $l->item->qty_per_pallet : 0), 2);
        $this->requires_cold = $lines->contains(fn (OrderLine $l) => (bool) $l->item?->requires_cold);
    }
}
