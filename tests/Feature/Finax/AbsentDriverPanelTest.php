<?php

namespace Tests\Feature\Finax;

use App\Filament\App\Pages\DriverRoster;
use App\Filament\App\Pages\GroupBuilder;
use App\Filament\App\Pages\PlanningBoard;
use App\Filament\App\Resources\Trips\Pages\EditTrip;
use App\Models\Trip;
use App\Services\Routing\PlanningService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AbsentDriverPanelTest extends TestCase
{
    use FinaxFixtures, RefreshDatabase;

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->linkWithFinax();
        $this->orderId = $this->api('POST', '/api/v1/orders', $this->shipment(12))->json('data.id');
        $this->driver->absences()->create(['source' => 'finax', 'date_from' => today(), 'date_to' => today()->addDay(), 'label' => 'Məzuniyyət']);
        $this->actingAs($this->makeUser($this->tenant));
        Filament::setCurrentPanel('app');
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Facades\URL::forceRootUrl(null);
        parent::tearDown();
    }

    public function test_planning_board_lists_the_driver_apart_and_warns(): void
    {
        Livewire::test(PlanningBoard::class) // opens on tomorrow
            ->assertSee(__('Həmin gün işdə deyil'))->assertSee('Məzuniyyət')
            ->set('selectedOrders', [$this->orderId])->set('manualDriverId', $this->driver->id)
            ->call('createManualTrip')
            ->assertNotified(Notification::make()->warning()->title(__('Reys :n yaradıldı', ['n' => 'R-'.today()->addDay()->format('ymd').'-001']))
                ->body(app(PlanningService::class)->absenceWarning($this->driver->fresh(), today()->addDay())));
        $this->assertSame($this->driver->id, Trip::query()->first()->driver_id, 'chosen by hand: allowed');
    }

    public function test_group_builder_does_not_take_the_absent_default_driver(): void
    {
        $page = Livewire::test(GroupBuilder::class);
        $this->assertSame('Məzuniyyət', strtok($page->instance()->bootData()['drivers'][0]['away'][0][2], ','));
        $page->call('save', ['date' => today()->toDateString()], [['vehicle_id' => $this->vehicle->id, 'driver_id' => null, 'order_ids' => [$this->orderId]]], false);
        $this->assertNull(Trip::query()->first()->driver_id);
    }

    public function test_trip_form_and_roster(): void
    {
        $trip = app(PlanningService::class)->createTrip(today(), $this->warehouse, $this->vehicle, $this->driver, [$this->orderId]);
        Livewire::test(EditTrip::class, ['record' => $trip->id])->assertSee('həmin gün işdə deyil')
            ->fillForm(['planned_date' => today()->addDays(5)->toDateString()])->assertDontSee('həmin gün işdə deyil (');
        $trip->delete();
        Livewire::test(DriverRoster::class)->assertSee('Məzuniyyət')->call('setFilter', 'off')->assertSee('Sürücü Nümunə')
            ->call('setFilter', 'idle')->assertDontSee('Sürücü Nümunə');
    }
}
