<?php

namespace Tests\Feature\Finax;

use App\Models\FinaxConnection;
use App\Models\Tenant;
use App\Services\Finax\FinaxLinkService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

abstract class FinaxTestCase extends TestCase
{
    use RefreshDatabase;

    protected const FINAX = 'https://finax.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.allow_private_webhooks' => true]); // no DNS lookups in tests
    }

    protected function newCode(Tenant $tenant): string
    {
        return app(CurrentTenant::class)->runAs($tenant, fn () => app(FinaxLinkService::class)->issueCode());
    }

    protected function pair(string $code, array $override = []): TestResponse
    {
        return $this->postJson('/api/finax/pair', $override + [
            'code' => $code,
            'finax_url' => self::FINAX,
            'hook_url' => self::FINAX.'/?page=logistic&action=hook',
            'firm' => 'Nümunə MMC',
            'voen' => '1234567890',
        ]);
    }

    /** @return array<string, mixed> the pairing data */
    protected function link(Tenant $tenant, array $override = []): array
    {
        return $this->pair($this->newCode($tenant), $override)->assertCreated()->json('data');
    }

    protected function connectionOf(Tenant $tenant): FinaxConnection
    {
        return FinaxConnection::query()->withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
    }
}
