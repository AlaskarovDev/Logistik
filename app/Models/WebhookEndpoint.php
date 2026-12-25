<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class WebhookEndpoint extends Model
{
    use BelongsToTenant, LogsActivity;

    /** Events a webhook endpoint can subscribe to. */
    public const EVENTS = [
        'order.created' => 'Sifariş yaradıldı',
        'order.updated' => 'Sifariş yeniləndi',
        'order.status_changed' => 'Sifariş statusu dəyişdi',
        'order.delivered' => 'Sifariş çatdırıldı (tam/qismən)',
        'order.failed' => 'Sifariş çatdırılmadı',
        'order.cancelled' => 'Sifariş ləğv edildi',
        'trip.dispatched' => 'Reys yola düşdü',
        'trip.completed' => 'Reys tamamlandı',
        'trip.expense' => 'Reys xərci (yaranma, dəyişmə, silinmə)',
        'payment.collected' => 'Ödəniş toplandı (COD)',
        'vehicle.temperature' => 'Soyuducunun temperaturu həddən kənardır',
        'receipt.completed' => 'Anbar qəbulu tamamlandı',
        'stock.adjusted' => 'Stok düzəlişi',
    ];

    public const MAX_CONSECUTIVE_FAILURES = 20;

    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    protected $attributes = ['is_active' => true, 'consecutive_failures' => 0];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'events' => 'array',
            'is_active' => 'boolean',
            'disabled_at' => 'datetime',
        ];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    public function subscribesTo(string $event): bool
    {
        $events = $this->events ?? [];

        return in_array('*', $events, true) || in_array($event, $events, true);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['name', 'url', 'events', 'is_active'])->logOnlyDirty();
    }
}
