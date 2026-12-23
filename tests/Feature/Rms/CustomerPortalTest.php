<?php

namespace Tests\Feature\Rms;

use App\Filament\App\Resources\Customers\Pages\EditCustomer;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\Orders\OrderService;
use App\Services\Portal\CustomerPortal;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class CustomerPortalTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Customer $customer;

    private Item $item;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant()->refresh();
        $this->actAsTenant($this->tenant);
        $this->customer = Customer::create(['code' => 'C1', 'name' => 'Mağaza Bir', 'address' => 'Bakı']);
        $this->item = Item::create(['sku' => 'S1', 'name' => 'Süd', 'price' => 2.5]);
        $this->url = app(CustomerPortal::class)->issue($this->customer);
    }

    private function setting(array $portal): void
    {
        $this->tenant->forceFill(['settings' => array_replace_recursive($this->tenant->settings ?? [], ['portal' => $portal])])->save();
    }

    private function order(string $customer): Order
    {
        return app(OrderService::class)->upsert(['customer_code' => $customer, 'lines' => [['sku' => 'S1', 'quantity' => 1]]], 'erp')[0];
    }

    public function test_customer_sees_only_own_orders(): void
    {
        Customer::create(['code' => 'C2', 'name' => 'Rəqib']);
        [$own, $foreign] = [$this->order('C1'), $this->order('C2')];
        $this->actAsTenant(null);

        $this->get($this->url)->assertOk()->assertSee('Mağaza Bir')->assertSee($own->number)->assertDontSee($foreign->number)
            ->assertDontSee('2.50')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->actAsTenant($this->tenant);
        $this->assertNotNull($this->customer->fresh()->portal_last_seen_at);
    }

    public function test_link_stops_working_when_renewed_revoked_or_switched_off(): void
    {
        $new = app(CustomerPortal::class)->issue($this->customer);
        $this->get($this->url)->assertNotFound();
        $this->get($new)->assertOk();
        $this->setting(['enabled' => false]);
        $this->get($new)->assertNotFound();
        $this->setting(['enabled' => true]);
        $this->customer->forceFill(['is_active' => false])->save();
        $this->get($new)->assertNotFound();
        $this->customer->forceFill(['is_active' => true])->save();
        $this->get($new)->assertOk();
        app(CustomerPortal::class)->revoke($this->customer);
        $this->get($new)->assertNotFound();
        $this->get('/p/'.str_repeat('a', 48))->assertNotFound();
        $this->get('/p/short')->assertNotFound();
    }

    public function test_customer_places_an_order_at_catalog_prices(): void
    {
        $staff = $this->makeUser($this->tenant);
        $foreignTenant = $this->makeTenant();
        $this->actAsTenant($foreignTenant);
        $foreign = Item::create(['sku' => 'X', 'name' => 'Yad mal', 'price' => 1]);
        $this->actAsTenant(null);

        $this->get($this->url.'/order')->assertOk()->assertSee('Süd')->assertDontSee('Yad mal');
        $this->post($this->url.'/order', ['delivery_date' => now()->addDay()->toDateString(), 'notes' => 'Səhər',
            'items' => [$this->item->id => 4, $foreign->id => 9], 'unit_price' => 0.01, 'customer_code' => 'C2'])->assertRedirect($this->url);

        $this->actAsTenant($this->tenant);
        $order = Order::query()->with('lines')->sole();
        $this->assertSame('portal', $order->source);
        $this->assertSame($this->customer->id, $order->customer_id);
        $this->assertCount(1, $order->lines);
        $this->assertEquals(2.5, $order->lines[0]->unit_price);
        $this->assertEquals(10, $order->total_amount);
        $this->assertSame(1, $staff->notifications()->count());
    }

    public function test_bad_orders_are_refused(): void
    {
        $post = fn (array $data) => $this->from($this->url.'/order')->post($this->url.'/order', $data + ['delivery_date' => now()->addDay()->toDateString(), 'items' => [$this->item->id => 1]]);
        $post(['items' => [$this->item->id => 0]])->assertSessionHasErrors('items');
        $post(['items' => [$this->item->id => -5]])->assertSessionHasErrors();
        $post(['delivery_date' => now()->subDays(2)->toDateString()])->assertSessionHasErrors('delivery_date');
        $this->setting(['allow_orders' => false]);
        $post([])->assertSessionHasErrors('items');
        $this->get($this->url.'/order')->assertNotFound();
        $this->actAsTenant($this->tenant);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_daily_limit(): void
    {
        for ($i = 0; $i < CustomerPortal::MAX_ORDERS_PER_DAY; $i++) {
            $this->order('C1');
        }
        Order::query()->update(['source' => 'portal']);
        $this->post($this->url.'/order', ['delivery_date' => now()->addDay()->toDateString(), 'items' => [$this->item->id => 1]])->assertSessionHasErrors('items');
    }

    public function test_panel_manages_the_link_and_the_token_never_leaks(): void
    {
        $token = $this->customer->fresh()->portal_token;
        $this->assertStringNotContainsString($token, (string) DB::table('customers')->value('portal_token'), 'encrypted at rest');
        $this->assertArrayNotHasKey('portal_token', $this->customer->fresh()->toArray());
        $this->assertStringNotContainsString($token, Activity::query()->get()->toJson());

        $this->actingAs($this->makeUser($this->tenant));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $page = Livewire::test(EditCustomer::class, ['record' => $this->customer->id])->assertOk()->assertDontSee($token);
        $page->mountAction('portal')->assertActionDataSet(['url' => $this->url])->callMountedAction()->assertHasNoActionErrors();
        $this->assertNotSame($token, $this->customer->fresh()->portal_token);
        Livewire::test(EditCustomer::class, ['record' => $this->customer->id])->callAction(['portal', 'revokePortal']);
        $this->assertNull($this->customer->fresh()->portal_token);
    }
}
