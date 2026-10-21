<?php

namespace App\Models;

use App\Enums\ReasonKind;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Reason extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    protected $attributes = ['is_active' => true, 'requires_photo' => false, 'requires_note' => false, 'sort' => 0];

    protected function casts(): array
    {
        return [
            'kind' => ReasonKind::class,
            'requires_photo' => 'boolean',
            'requires_note' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function scopeOfKind(Builder $query, ReasonKind $kind): Builder
    {
        return $query->where('kind', $kind->value)->where('is_active', true)->orderBy('sort')->orderBy('name');
    }

    /** @return array<string, array<int, array{0: string, 1: string}>> default reason codes for new tenants */
    public static function defaults(): array
    {
        return [
            ReasonKind::DeliveryFailed->value => [
                ['CLOSED', 'Mağaza bağlı idi'], ['REFUSED', 'Müştəri qəbul etmədi'], ['NO_MONEY', 'Ödəniş edilmədi'],
                ['NO_RECEIVER', 'Qəbul edən şəxs yox idi'], ['WRONG_ADDRESS', 'Ünvan səhvdir'], ['NO_TIME', 'Vaxt çatmadı'],
            ],
            ReasonKind::PartialDelivery->value => [
                ['SHORTAGE', 'Maşında çatışmazlıq'], ['DAMAGED', 'Zədələnmiş məhsul'], ['CUSTOMER_REDUCED', 'Müştəri miqdarı azaltdı'],
                ['EXPIRED', 'Son istifadə tarixi problemi'],
            ],
            ReasonKind::Return->value => [
                ['EXPIRED', 'Vaxtı keçib'], ['DAMAGED', 'Zədəli'], ['UNSOLD', 'Satılmayıb'],
            ],
            ReasonKind::StockAdjustment->value => [
                ['COUNT', 'Sayım fərqi'], ['FOUND', 'Tapıldı'], ['LOST', 'İtki'],
            ],
            ReasonKind::Damage->value => [
                ['BROKEN', 'Sınıb'], ['WET', 'Islanıb'], ['EXPIRED', 'Vaxtı keçib'],
            ],
        ];
    }
}
