<?php

namespace App\Integrations\Telematics;

use App\Models\TrackerConnection;
use App\Support\Http\OutboundUrlGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Wialon Remote API: token login, last message of every unit and the value of
 * its temperature sensor. The token needs the "Online tracking" right only.
 */
class WialonClient
{
    public const DEFAULT_URL = 'https://hst-api.wialon.com';

    /** Base info, advanced properties (uid), last message with position, sensors. */
    private const UNIT_FLAGS = 0x1 | 0x100 | 0x400 | 0x1000;

    /** What Wialon returns when a sensor has no valid value. */
    private const NO_VALUE = -348201.0;

    private const ERRORS = [1 => 'sessiya bitib', 4 => 'yanlış sorğu', 7 => 'icazə yoxdur', 8 => 'token yanlışdır və ya vaxtı bitib', 1003 => 'eyni anda çox sorğu'];

    private ?string $sid = null;

    public function __construct(private TrackerConnection $connection)
    {
    }

    /** @return list<array{ids: list<string>, name: string, lat: float|null, lng: float|null, speed_kmh: float|null, heading: int|null, temperature_c: float|null, recorded_at: Carbon}> */
    public function units(): array
    {
        $this->sid = $this->call('token/login', ['token' => (string) $this->connection->setting('secret'), 'fl' => 1])['eid']
            ?? throw new RuntimeException(__('Wialon sessiya vermədi.'));

        try {
            $items = $this->call('core/search_items', [
                'spec' => ['itemsType' => 'avl_unit', 'propName' => 'sys_name', 'propValueMask' => '*', 'sortType' => 'sys_name'],
                'force' => 1, 'flags' => self::UNIT_FLAGS, 'from' => 0, 'to' => 0,
            ])['items'] ?? [];
            $units = array_values(array_filter($items, fn (array $u) => ! empty($u['pos']['t'])));
            $temperatures = $this->temperatures($units);
        } finally {
            try {
                $this->call('core/logout', []);
            } catch (RuntimeException) {
                // The session expires by itself.
            }
        }

        return array_map(fn (array $u) => [
            'ids' => array_values(array_filter([(string) ($u['uid'] ?? ''), (string) $u['id'], (string) ($u['nm'] ?? '')])),
            'name' => (string) ($u['nm'] ?? $u['id']),
            'lat' => isset($u['pos']['y']) ? (float) $u['pos']['y'] : null,
            'lng' => isset($u['pos']['x']) ? (float) $u['pos']['x'] : null,
            'speed_kmh' => isset($u['pos']['s']) ? (float) $u['pos']['s'] : null,
            'heading' => isset($u['pos']['c']) ? (int) $u['pos']['c'] : null,
            'temperature_c' => $temperatures[$u['id']] ?? null,
            'recorded_at' => Carbon::createFromTimestamp((int) $u['pos']['t'], config('app.timezone')),
        ], $units);
    }

    /** @return array<int, float> unit id => °C */
    private function temperatures(array $units): array
    {
        $wanted = mb_strtolower(trim((string) $this->connection->setting('temp_sensor', '')));
        $sensors = [];
        foreach ($units as $unit) {
            foreach ($unit['sens'] ?? [] as $sensor) {
                $name = mb_strtolower((string) ($sensor['n'] ?? ''));
                if ($wanted !== '' ? $name === $wanted : ($sensor['t'] ?? '') === 'temperature') {
                    $sensors[$unit['id']] = (int) $sensor['id'];
                    break;
                }
            }
        }

        $result = [];
        foreach (array_chunk($sensors, 50, true) as $chunk) {
            $answers = $this->call('core/batch', ['params' => array_values(array_map(
                // flags 0: an old value must not look like a fresh one when the sensor is gone.
                fn (int $sensor, int $unit) => ['svc' => 'unit/calc_last_message', 'params' => ['unitId' => $unit, 'sensors' => [$sensor], 'flags' => 0]],
                $chunk, array_keys($chunk),
            )), 'flags' => 0]);
            foreach (array_keys($chunk) as $i => $unitId) {
                $value = $answers[$i][$sensors[$unitId]] ?? null;
                if (is_numeric($value) && $value > self::NO_VALUE + 1) {
                    $result[$unitId] = (float) $value;
                }
            }
        }

        return $result;
    }

    private function call(string $service, array $params): array
    {
        $url = rtrim((string) $this->connection->setting('base_url', self::DEFAULT_URL), '/').'/wialon/ajax.html';
        try {
            // The token goes in the body, so it does not end up in access logs.
            $response = Http::asForm()->timeout(30)->withoutRedirecting()->withOptions(OutboundUrlGuard::pinnedOptions($url))
                ->post($url, ['svc' => $service, 'params' => json_encode((object) $params, JSON_THROW_ON_ERROR)] + ($this->sid ? ['sid' => $this->sid] : []));
        } catch (ConnectionException $e) {
            throw new RuntimeException(__('Wialon serverinə qoşulmaq olmur: :e', ['e' => mb_substr($e->getMessage(), 0, 200)]));
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException("Wialon: HTTP {$response->status()}");
        }
        $data = $response->json();
        if (! empty($data['error'])) {
            throw new RuntimeException('Wialon: '.__(self::ERRORS[$data['error']] ?? 'xəta').' ('.$data['error'].')');
        }

        return $data;
    }
}
