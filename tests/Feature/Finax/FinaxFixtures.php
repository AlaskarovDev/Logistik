<?php

namespace Tests\Feature\Finax;

use App\Enums\ReasonKind;
use App\Models\ApiClient;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Reason;
use App\Models\Tenant;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Delivery\DeliveryService;
use App\Services\Routing\PlanningService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** A company linked with Finax: API key, webhook endpoint, one driver with a vehicle. */
trait FinaxFixtures
{
    private Tenant $tenant;

    private string $key;

    private Warehouse $warehouse;

    private Vehicle $vehicle;

    private Driver $driver;

    private function linkWithFinax(): void
    {
        config(['integrations.routing.vroom_url' => null, 'integrations.routing.osrm_url' => null, 'app.url' => 'https://logistic.example.test']);
        \Illuminate\Support\Facades\URL::forceRootUrl('https://logistic.example.test');
        \Illuminate\Support\Facades\URL::forceScheme('https');
        Storage::fake('local');
        Queue::fake();

        $this->tenant = $this->makeTenant(attributes: ['slug' => 'demo']);
        $this->key = $this->finaxKey($this->tenant);
        $this->actAsTenant($this->tenant);
        WebhookEndpoint::create(['name' => 'Finax', 'url' => 'https://finax.example.test/?page=logistic&action=hook', 'secret' => 's', 'events' => ['*']]);
        $this->warehouse = Warehouse::create(['code' => 'W1', 'name' => 'Mərkəzi anbar', 'lat' => 40.38, 'lng' => 49.85]);
        $this->vehicle = Vehicle::create(['plate' => '10-AB-123', 'capacity_kg' => 5000]);
        $this->driver = Driver::create(['code' => 'HR7', 'name' => 'Sürücü Nümunə', 'default_vehicle_id' => $this->vehicle->id,
            'pay_per_trip' => 20, 'pay_per_stop' => 2]);
        Reason::firstOrCreate(['kind' => ReasonKind::DeliveryFailed->value, 'code' => 'CLOSED'], ['name' => 'Bağlı idi']);
    }

    /** @param  list<string>|null  $scopes */
    private function finaxKey(Tenant $tenant, ?array $scopes = null): string
    {
        $this->actAsTenant($tenant);
        $client = new ApiClient(['name' => 'Finax', 'default_source' => 'finax', 'scopes' => $scopes ?? [
            'master:read', 'master:write', 'orders:read', 'orders:write', 'trips:read', 'stock:read', 'stock:write', 'drivers:write', 'users:sync',
        ]]);
        $key = $client->issueKey();
        $client->save();

        return $key;
    }

    private function api(string $method, string $uri, array $data = [], ?string $key = null): \Illuminate\Testing\TestResponse
    {
        $response = $this->json($method, $uri, $data, ['Authorization' => 'Bearer '.($key ?? $this->key)]);
        $this->actAsTenant($this->tenant);

        return $response;
    }

    /** What Finax sends for a shipment. */
    private function shipment(int $id, array $overrides = []): array
    {
        return [...[
            'external_id' => "ship:{$id}",
            'number' => 'LG'.str_pad((string) $id, 5, '0', STR_PAD_LEFT),
            'type' => 'delivery',
            'customer' => ['code' => 'FX31', 'external_id' => 'p:31', 'name' => 'Nümunə Market MMC', 'phone' => '+994500000000',
                'address' => 'Bakı, Nümunə küç. 1', 'tax_id' => '1234567890', 'lat' => 40.40, 'lng' => 49.86],
            'warehouse_code' => 'W1',
            'order_date' => today()->toDateString(),
            'delivery_date' => today()->toDateString(),
            'payment_method' => 'cash',
            'cod_amount' => 118.0,
            'currency' => 'AZN',
            'ship_to_name' => 'Nümunə Market MMC',
            'ship_to_address' => 'Bakı, Nümunə küç. 1',
            'ship_to_phone' => '+994500000000',
            'notes' => null,
            'lines' => [
                ['external_line_id' => (string) ($id * 10 + 1), 'item_external_id' => 'n:501', 'sku' => 'SU-05', 'name' => 'Su 0.5 l', 'unit' => 'ədəd', 'quantity' => 100, 'unit_price' => 0.5],
                ['external_line_id' => (string) ($id * 10 + 2), 'item_external_id' => 'n:502', 'sku' => 'N502', 'name' => 'Çay 100 q', 'unit' => 'ədəd', 'quantity' => 20, 'unit_price' => 3.4],
            ],
            'meta' => ['finax' => ['mod' => 'sales', 'type' => 'invoice', 'id' => 9000 + $id, 'label' => "Qaimə №{$id}", 'url' => '/?page=sales&id='.(9000 + $id)]],
        ], ...$overrides];
    }

    private function sendItems(): \Illuminate\Testing\TestResponse
    {
        return $this->api('POST', '/api/v1/items/batch', $this->itemsRequest());
    }

    private function itemsRequest(): array
    {
        return ['items' => [
            ['external_id' => 'n:501', 'sku' => 'SU-05', 'name' => 'Su 0.5 l', 'unit' => 'ədəd', 'price' => 0.5, 'barcode' => '4760000000017'],
            ['external_id' => 'n:502', 'sku' => 'N502', 'name' => 'Çay 100 q', 'unit' => 'ədəd', 'price' => 3.4],
        ]];
    }

    /** @param  list<array>  $shipments */
    private function dispatched(array $shipments): Trip
    {
        $ids = array_map(fn (array $s) => $this->api('POST', '/api/v1/orders', $s)->assertCreated()->json('data.id'), $shipments);
        $planning = app(PlanningService::class);
        $trip = $planning->createTrip(today(), $this->warehouse, $this->vehicle, $this->driver, $ids);
        $planning->markReady($trip);

        return $planning->start($trip->fresh());
    }

    /** Report one outcome per external id at the only / given stop. */
    private function deliver(Trip $trip, array $outcomes, ?array $payment = null, array $extra = []): \App\Models\ProofOfDelivery
    {
        $orders = Order::query()->with('lines')->whereIn('external_id', array_keys($outcomes))->get();

        $stop = $trip->stops()->findOrFail($orders->first()->trip_stop_id);

        return app(DeliveryService::class)->complete($stop, $this->driver, [
            'client_uuid' => (string) Str::uuid(),
            'recipient_name' => 'Qəbul Edən',
            'lat' => $stop->lat, 'lng' => $stop->lng,
            'orders' => $orders->map(fn (Order $o) => ['order_id' => $o->id] + $outcomes[$o->external_id])->all(),
            'payment' => $payment,
            ...$extra,
        ], UploadedFile::fake()->image('s.png', 20, 20), [UploadedFile::fake()->image('p.jpg', 20, 20)]);
    }

    private function hook(string $event, ?string $externalId = null): ?array
    {
        return $this->hooks($event, $externalId)->last();
    }

    private function hooks(string $event, ?string $externalId = null): \Illuminate\Support\Collection
    {
        return WebhookDelivery::query()->where('event', $event)->orderBy('id')->get()->pluck('payload')
            ->filter(fn (array $p) => $externalId === null || ($p['data']['external_id'] ?? null) === $externalId)->values();
    }

    /** Writes the example for the Finax side when FINAX_FIXTURES_DIR is set. */
    private function fixture(string $name, ?array $json): void
    {
        $this->assertNotNull($json, $name);
        if ($dir = getenv('FINAX_FIXTURES_DIR')) {
            file_put_contents("{$dir}/{$name}.json", json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        }
    }
}
