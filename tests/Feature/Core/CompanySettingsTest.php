<?php

namespace Tests\Feature\Core;

use App\Filament\App\Pages\CompanySettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CompanySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_updates_operational_settings(): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant));
        $this->actAsTenant($tenant);
        Filament::setCurrentPanel('app');

        $this->get(CompanySettings::getUrl())->assertOk()->assertSee('Geofence');

        Livewire::test(CompanySettings::class)
            ->set('data.settings.delivery.geofence_m', 150)
            ->set('data.settings.delivery.require_signature', true)
            ->set('data.settings.fleet.checklist', [['key' => 'tires', 'label' => 'Təkərlər']])
            ->set('data.name', 'Yeni Ad MMC')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified();

        $tenant->refresh();
        $this->assertSame('Yeni Ad MMC', $tenant->name);
        $this->assertSame(150, (int) $tenant->setting('delivery.geofence_m'));
        $this->assertTrue($tenant->setting('delivery.require_signature'));
        $this->assertSame([['key' => 'tires', 'label' => 'Təkərlər']], $tenant->setting('fleet.checklist'));
        $this->assertTrue((bool) $tenant->setting('delivery.geofence_enforced'), 'untouched settings are kept');
    }

    public function test_only_users_with_settings_permission(): void
    {
        $tenant = $this->makeTenant();
        $this->actingAs($this->makeUser($tenant, ['dispatcher']));

        $this->get(CompanySettings::getUrl(panel: 'app'))->assertForbidden();
    }
}
