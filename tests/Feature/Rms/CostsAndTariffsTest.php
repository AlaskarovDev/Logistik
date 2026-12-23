<?php

namespace Tests\Feature\Rms;

use App\Enums\TripStatus;
use App\Filament\App\Pages\CompanySettings;
use App\Filament\App\Pages\CostReport;
use App\Filament\App\Resources\Orders\OrderResource;
use App\Filament\App\Resources\Orders\Pages\EditOrder;
use App\Filament\App\Resources\Tariffs\Pages\CreateTariff;
use App\Filament\App\Resources\Tariffs\Pages\ListTariffs;
use App\Filament\App\Resources\Tariffs\TariffResource;
use App\Filament\App\Resources\Trips\Pages\ViewTrip;
use App\Filament\App\Resources\Trips\RelationManagers\ExpensesRelationManager;
use App\Filament\App\Resources\Trips\TripResource;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\Item;
use App\Models\Order;
use App\Models\Reason;
use App\Models\Region;
use App\Models\Tariff;
use App\Models\Tenant;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Services\Costs\TripEconomics;
use App\Services\Delivery\DeliveryService;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class CostsAndTariffsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null]);
        $this->tenant = $this->makeTenant();
        $this->actAsTenant($this->tenant);
    }

    private function order(string $code, float $kg = 100, float $price = 500, array $extra = []): Order
    {
        Customer::firstOrCreate(['code' => $code], ['name' => "Market {$code}", 'lat' => 40.40 + strlen($code) / 100, 'lng' => 49.86]);

        return app(OrderService::class)->upsert(['customer_code' => $code, 'delivery_date' => today()->toDateString(),
            'lines' => [['name' => 'Su', 'quantity' => 10, 'unit_price' => $price / 10, 'weight_kg' => $kg]], ...$extra], 'manual')[0];
    }

    private function trip(array $orders): Trip
    {
        $warehouse = Warehouse::create(['code' => 'W', 'name' => 'Depot', 'lat' => 40.38, 'lng' => 49.85]);
        $vehicle = Vehicle::create(['plate' => '10-AA-001', 'fuel_norm_l100' => 20, 'fuel_type' => 'diesel', 'cost_per_km' => 0.1]);
        $driver = Driver::create(['code' => 'D', 'name' => 'Elçin', 'allow_remote_delivery' => true, 'pay_per_trip' => 10, 'pay_per_stop' => 2]);
        $trip = app(PlanningService::class)->createTrip(today(), $warehouse, $vehicle, $driver, collect($orders)->pluck('id')->all());
        app(PlanningService::class)->markReady($trip);

        return $trip;
    }

    public function test_the_most_specific_valid_tariff_sets_the_fee(): void
    {
        $zone = Zone::create(['name' => 'Mərkəz', 'code' => 'Z']);
        $region = Region::create(['code' => 'R', 'name' => 'Bakı']);
        $customer = Customer::create(['code' => 'A', 'name' => 'Market A', 'zone_id' => $zone->id, 'zone_locked' => true, 'region_id' => $region->id]);
        $fee = fn (array $extra = []) => (float) $this->order('A', 100, 500, $extra)->delivery_fee;

        $this->assertNull($this->order('A')->delivery_fee);
        Tariff::create(['name' => 'Ümumi', 'base_fee' => 5, 'per_kg' => 0.05]);
        $this->assertSame(10.0, $fee());
        Tariff::create(['name' => 'Region', 'region_id' => $region->id, 'base_fee' => 7]);
        $this->assertSame(7.0, $fee());
        Tariff::create(['name' => 'Zona', 'zone_id' => $zone->id, 'base_fee' => 3, 'min_fee' => 4]);
        $this->assertSame(4.0, $fee());
        Tariff::create(['name' => 'Müştəri', 'customer_id' => $customer->id, 'base_fee' => 2, 'free_from_amount' => 1000]);
        $this->assertSame(2.0, $fee());
        $this->assertSame(0.0, (float) $this->order('A', 100, 1000)->delivery_fee);
        Tariff::create(['name' => 'Köhnə', 'customer_id' => $customer->id, 'base_fee' => 99, 'valid_until' => today()->subDay()]);
        Tariff::create(['name' => 'Bağlı', 'customer_id' => $customer->id, 'base_fee' => 98, 'is_active' => false]);
        $this->assertSame(2.0, $fee());
        $this->assertSame(10.0, (float) $this->order('B')->delivery_fee, 'another customer gets the general one');
        $this->assertSame(15.5, $fee(['delivery_fee' => 15.5]), 'a given fee wins');
    }

    public function test_cold_and_pallet_prices(): void
    {
        Item::create(['sku' => 'DND', 'name' => 'Dondurma', 'requires_cold' => true, 'qty_per_pallet' => 100]);
        Tariff::create(['name' => 'T', 'base_fee' => 10, 'per_pallet' => 20, 'cold_surcharge_pct' => 50]);
        $order = $this->order('A', 0, 0, ['lines' => [['sku' => 'DND', 'quantity' => 200, 'unit_price' => 1]]]);
        $this->assertSame(75.0, (float) $order->delivery_fee); // (10 + 2×20) × 1.5
    }

    public function test_trip_cost_is_estimated_then_frozen_when_closed(): void
    {
        Tariff::create(['name' => 'T', 'base_fee' => 20]);
        $orders = [$this->order('A'), $this->order('BB'), $this->order('CCC')];
        $trip = $this->trip($orders);
        $trip->forceFill(['planned_distance_m' => 50000])->save();
        FuelLog::create(['vehicle_id' => $trip->vehicle_id, 'filled_at' => now()->subDays(3), 'liters' => 100, 'amount' => 110]);

        $e = app(TripEconomics::class)->for($trip->fresh());
        // 50 km: 10 l × 1.10 + 50 × 0.1 + (10 + 3 × 2) = 11 + 5 + 16
        $this->assertSame([11.0, 5.0, 16.0, 32.0, 60.0, 28.0, true, []], [$e['fuel'], $e['vehicle'], $e['driver'], $e['total'], $e['fees'], $e['profit'], $e['estimate'], $e['missing']]);

        app(PlanningService::class)->start($trip);
        $trip->forceFill(['start_odometer_km' => 1000])->save();
        Reason::firstOrCreate(['kind' => 'delivery_failed', 'code' => 'closed'], ['name' => 'Bağlı']);
        foreach ($trip->stops()->with(['orders', 'trip'])->get() as $i => $stop) {
            app(DeliveryService::class)->complete($stop, $trip->driver, ['client_uuid' => (string) Str::uuid(), 'orders' => $stop->orders->map(fn ($o) => [
                'order_id' => $o->id, 'outcome' => $i === 2 ? 'failed' : 'delivered', 'reason_code' => $i === 2 ? 'closed' : null])->all()]);
        }
        app(PlanningService::class)->complete($trip->fresh(), ['odometer_km' => 1100]);

        // The failed order goes back to planning and prices change: the closed trip keeps its figures.
        app(OrderService::class)->transition(Order::where('status', 'failed')->sole(), \App\Enums\OrderStatus::New);
        $trip->vehicle->update(['cost_per_km' => 9]);
        TripExpense::create(['trip_id' => $trip->id, 'type' => 'toll', 'amount' => 3]);
        $e = app(TripEconomics::class)->for($trip->fresh());
        // 100 km by odometer: 20 l × 1.10 + 100 × 0.1 + (10 + 2 × 2) + 3
        $this->assertSame([true, 22.0, 10.0, 14.0, 3.0, 49.0, 40.0, -9.0, 1000.0, 4.9, false],
            [$e['km_actual'], (float) $e['fuel'], (float) $e['vehicle'], (float) $e['driver'], $e['expenses'], $e['total'], (float) $e['fees'], $e['profit'], (float) $e['goods'], $e['pct_of_goods'], $e['estimate']]);
    }

    public function test_missing_prices_are_named_and_the_price_list_is_the_fallback(): void
    {
        $trip = $this->trip([$this->order('A')]);
        $this->assertSame([__('yanacağın qiyməti')], app(TripEconomics::class)->for($trip)['missing']);

        $this->actingAs($this->makeUser($this->tenant));
        Filament::setCurrentPanel('app');
        $this->tenant->refresh();
        Livewire::test(CompanySettings::class)->set('data.settings.costs.fuel_prices.diesel', 1.2)->call('save')->assertHasNoErrors();
        $this->actAsTenant($this->tenant->refresh());
        $this->app->forgetInstance(TripEconomics::class);
        $this->assertSame([1.2, []], [($e = app(TripEconomics::class)->for($trip->fresh()))['fuel_price'], $e['missing']]);
    }

    public function test_panel_tariffs_order_fee_expenses_and_report(): void
    {
        $this->actingAs($this->makeUser($this->tenant));
        Filament::setCurrentPanel('app');
        $item = Item::create(['sku' => 'A1', 'name' => 'Su', 'price' => 5]);
        $order = $this->order('A', 10, 50, ['lines' => [['sku' => 'A1', 'quantity' => 1, 'unit_price' => 5]]]);

        Livewire::test(CreateTariff::class)->fillForm(['name' => 'Ümumi', 'base_fee' => 12])->call('create')->assertHasNoFormErrors();
        $this->get(TariffResource::getUrl())->assertOk()->assertSee('Ümumi');
        Livewire::test(ListTariffs::class)->callAction('reapply')->assertNotified();
        $this->assertSame(12.0, (float) $order->refresh()->delivery_fee);

        Livewire::test(EditOrder::class, ['record' => $order->id])->assertFormSet(['delivery_fee' => null])->fillForm(['delivery_fee' => 30])->call('save')->assertHasNoFormErrors();
        $this->assertSame([30.0, true], [(float) $order->refresh()->delivery_fee, $order->delivery_fee_manual]);
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->assertSee(\Illuminate\Support\Number::format(30, 2, locale: 'az'));
        Livewire::test(EditOrder::class, ['record' => $order->id])->fillForm(['delivery_fee' => null])->call('save')->assertHasNoFormErrors();
        $this->assertSame([12.0, false], [(float) $order->refresh()->delivery_fee, $order->delivery_fee_manual]);

        $trip = $this->trip([$order]);
        $this->get(TripResource::getUrl('view', ['record' => $trip]))->assertOk()->assertSee('Xərc və mənfəət');
        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => ViewTrip::class])
            ->callTableAction('create', data: ['type' => 'parking', 'amount' => 4.5])->assertHasNoTableActionErrors();
        $this->assertSame(4.5, TripExpense::sole()->amount);

        foreach (['trip', 'vehicle', 'driver', 'region', 'day'] as $group) {
            Livewire::test(CostReport::class)->set('groupBy', $group)->assertOk()->assertSee(['trip' => $trip->number, 'vehicle' => '10-AA-001', 'driver' => 'Elçin', 'region' => '—', 'day' => today()->format('d.m.Y')][$group]);
        }
        Livewire::test(CostReport::class)->call('export')->assertFileDownloaded();
    }

    public function test_a_dispatcher_does_not_see_costs_and_keeps_the_fee_on_edit(): void
    {
        $order = $this->order('A', 10, 50, ['delivery_fee' => 33]);
        $trip = $this->trip([$this->order('BB')]);
        $this->actingAs($this->makeUser($this->tenant, ['dispatcher']));
        Filament::setCurrentPanel('app');
        $this->get(TripResource::getUrl('view', ['record' => $trip]))->assertOk()->assertDontSee('Xərc və mənfəət');
        $this->get(CostReport::getUrl())->assertForbidden();
        $this->get(TariffResource::getUrl())->assertForbidden();

        Item::create(['sku' => 'A1', 'name' => 'Su']);
        Livewire::test(EditOrder::class, ['record' => $order->id])
            ->fillForm(['priority' => 5, 'lines' => [['item_id' => Item::first()->id, 'quantity' => 2, 'unit_price' => 1]]])->call('save')->assertHasNoFormErrors();
        $this->assertSame([5, 33.0], [$order->refresh()->priority, (float) $order->delivery_fee]);
    }
}
