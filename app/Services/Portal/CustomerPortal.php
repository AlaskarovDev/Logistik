<?php

namespace App\Services\Portal;

use App\Models\Customer;
use App\Models\Item;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Support\Modules;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantScope;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A customer's own page: their orders, tracking and new orders. Access is a
 * long secret link per customer that staff can renew or switch off.
 */
class CustomerPortal
{
    public const MAX_ORDERS_PER_DAY = 20;

    public function __construct(private CurrentTenant $current, private OrderService $orders)
    {
    }

    /** Create the link, or replace it so the old one stops working. */
    public function issue(Customer $customer): string
    {
        $token = Str::random(48);
        $customer->forceFill(['portal_token' => $token, 'portal_token_hash' => hash('sha256', $token)])->save();
        activity('portal')->performedOn($customer)->event('portal_link_issued')->log('portal_link_issued');

        return $this->url($customer);
    }

    public function revoke(Customer $customer): void
    {
        $customer->forceFill(['portal_token' => null, 'portal_token_hash' => null])->save();
        activity('portal')->performedOn($customer)->event('portal_link_revoked')->log('portal_link_revoked');
    }

    public function url(Customer $customer): ?string
    {
        return $customer->portal_token ? route('portal', $customer->portal_token) : null;
    }

    /** @return array{0: Tenant, 1: Customer}|null */
    public function resolve(string $token): ?array
    {
        if (preg_match('/^[A-Za-z0-9]{48}$/', $token) !== 1) {
            return null;
        }
        $customer = Customer::query()->withoutGlobalScope(TenantScope::class)->where('portal_token_hash', hash('sha256', $token))->first();
        $tenant = $customer ? Tenant::query()->find($customer->tenant_id) : null;

        return $customer?->is_active && $tenant?->isLicenseValid() && $tenant->hasModule(Modules::RMS)
            && $tenant->setting('portal.enabled', true) ? [$tenant, $customer] : null;
    }

    /**
     * @param  array{delivery_date: string, notes?: string|null, items: array<int|string, mixed>}  $data  item id => quantity
     */
    public function placeOrder(Customer $customer, array $data): Order
    {
        if (! $this->current->getOrFail()->setting('portal.allow_orders', true)) {
            throw ValidationException::withMessages(['items' => __('Onlayn sifariş bağlıdır.')]);
        }
        if (Order::query()->where('customer_id', $customer->id)->where('source', 'portal')->where('created_at', '>=', today())->count() >= self::MAX_ORDERS_PER_DAY) {
            throw ValidationException::withMessages(['items' => __('Bu gün üçün sifariş limiti dolub. Bizimlə əlaqə saxlayın.')]);
        }
        $quantities = collect($data['items'])->map(fn ($q) => (float) $q)->filter(fn (float $q) => $q > 0);
        $items = Item::query()->where('is_active', true)->whereIn('id', $quantities->keys())->get();
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['items' => __('Ən azı bir məhsulun miqdarını yazın.')]);
        }

        $order = $this->orders->upsert([
            'customer_code' => $customer->code,
            'delivery_date' => $data['delivery_date'],
            'payment_method' => $customer->payment_terms === 'credit' ? 'credit' : 'cash',
            'notes' => $data['notes'] ?? null,
            // Prices come from the catalog, never from the browser.
            'lines' => $items->map(fn (Item $i) => ['sku' => $i->sku, 'name' => $i->name, 'unit' => $i->unit, 'quantity' => $quantities[$i->id], 'unit_price' => (float) $i->price])->values()->all(),
        ], 'portal', 'portal')[0];

        $staff = User::query()->ofTenant($customer->tenant_id)->where('is_active', true)->get()->filter(fn (User $u) => Gate::forUser($u)->allows('orders.create'));
        if ($staff->isNotEmpty()) {
            Notification::make()->info()->title(__('Yeni onlayn sifariş: :n', ['n' => $order->number]))
                ->body($customer->name.' · '.$order->delivery_date->format('d.m.Y'))->sendToDatabase($staff);
        }

        return $order;
    }
}
