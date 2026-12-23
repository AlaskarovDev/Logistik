<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\Portal\CustomerPortal;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Public pages behind a customer's secret link. Shows that customer's data only. */
class CustomerPortalController extends Controller
{
    public function __construct(private CustomerPortal $portal, private CurrentTenant $current)
    {
    }

    public function show(string $token): Response
    {
        return $this->with($token, function (Tenant $tenant, Customer $customer) use ($token) {
            if ($customer->portal_last_seen_at === null || $customer->portal_last_seen_at->lt(now()->subMinutes(10))) {
                $customer->forceFill(['portal_last_seen_at' => now()])->saveQuietly();
            }
            $orders = Order::query()->with(['lines', 'tripStop', 'trip'])->where('customer_id', $customer->id)
                ->where(fn ($q) => $q->where('created_at', '>=', now()->subDays(90))->orWhereNotIn('status', [
                    OrderStatus::Delivered->value, OrderStatus::PartiallyDelivered->value, OrderStatus::Returned->value, OrderStatus::Cancelled->value]))
                ->orderByDesc('id')->limit(100)->get();

            return $this->page('public.portal', [
                'token' => $token, 'company' => $tenant->name, 'phone' => $tenant->phone, 'customer' => $customer, 'orders' => $orders,
                'timezone' => $tenant->timezone, 'canOrder' => (bool) $tenant->setting('portal.allow_orders', true),
                'showPrices' => (bool) $tenant->setting('portal.show_prices', false),
            ]);
        });
    }

    public function create(string $token): Response
    {
        return $this->with($token, function (Tenant $tenant, Customer $customer) use ($token) {
            abort_unless((bool) $tenant->setting('portal.allow_orders', true), 404);

            return $this->page('public.portal-order', [
                'token' => $token, 'company' => $tenant->name, 'customer' => $customer,
                'items' => Item::query()->where('is_active', true)->orderBy('category')->orderBy('name')->limit(2000)->get(['id', 'sku', 'name', 'unit', 'category', 'price']),
                'showPrices' => (bool) $tenant->setting('portal.show_prices', false),
                'minDate' => now($tenant->timezone)->toDateString(), 'date' => now($tenant->timezone)->addDay()->toDateString(),
            ]);
        });
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        return $this->with($token, function (Tenant $tenant, Customer $customer) use ($request, $token) {
            $today = now($tenant->timezone);
            $data = $request->validate([
                'delivery_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today->toDateString(), 'before:'.$today->copy()->addDays(60)->toDateString()],
                'notes' => ['nullable', 'string', 'max:500'],
                'items' => ['required', 'array', 'max:2000'],
                'items.*' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            ]);
            $order = $this->portal->placeOrder($customer, $data);

            return redirect()->route('portal', $token)->with('placed', $order->number);
        });
    }

    private function with(string $token, Closure $callback): mixed
    {
        [$tenant, $customer] = $this->portal->resolve($token) ?? abort(404);

        return $this->current->runAs($tenant, fn () => $callback($tenant, $customer));
    }

    private function page(string $view, array $data): Response
    {
        // Rendered here, while the tenant is active. The link is a secret: keep it out of caches, referrers and search engines.
        return response(view($view, $data)->render())
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store');
    }
}
