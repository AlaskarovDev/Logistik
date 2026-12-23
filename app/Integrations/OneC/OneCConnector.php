<?php

namespace App\Integrations\OneC;

use App\Integrations\ErpConnector;
use App\Models\ErpConnection;
use App\Models\Order;
use App\Support\Http\OutboundUrlGuard;
use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * 1C:Enterprise connector over the standard OData interface
 * (…/odata/standard.odata). Entity and field names differ between
 * configurations, so they come from settings.mapping (defaults: 1C:УТ 11 /
 * ERP 2). Results go back to 1C through webhooks to a 1C HTTP service
 * (see docs/1c), so pushOrderResult() is not used.
 */
class OneCConnector implements ErpConnector
{
    private const PAGE = 500;

    public function __construct(private ErpConnection $connection)
    {
    }

    public static function defaultMapping(): array
    {
        return [
            'customers' => [
                'entity' => 'Catalog_Контрагенты',
                'filter' => 'DeletionMark eq false and IsFolder eq false',
                'fields' => ['external_id' => 'Ref_Key', 'code' => 'Code', 'name' => 'Description', 'legal_name' => 'НаименованиеПолное', 'tax_id' => 'ИНН'],
            ],
            'items' => [
                'entity' => 'Catalog_Номенклатура',
                'filter' => 'DeletionMark eq false and IsFolder eq false',
                'fields' => ['external_id' => 'Ref_Key', 'sku' => 'Code', 'name' => 'Description', 'barcode' => 'Артикул'],
            ],
            'orders' => [
                'entity' => 'Document_ЗаказКлиента',
                'filter' => 'Posted eq true and DeletionMark eq false',
                'date_field' => 'Date',
                'lines' => 'Товары',
                'fields' => [
                    'external_id' => 'Ref_Key', 'number' => 'Number', 'order_date' => 'Date', 'delivery_date' => 'ДатаОтгрузки',
                    'customer_external_id' => 'Контрагент_Key', 'warehouse_external_id' => 'Склад_Key', 'notes' => 'Комментарий',
                ],
                'line_fields' => [
                    'line_no' => 'LineNumber', 'item_external_id' => 'Номенклатура_Key', 'quantity' => 'Количество',
                    'unit_price' => 'Цена', 'amount' => 'Сумма',
                ],
            ],
        ];
    }

    public function test(): string
    {
        $response = $this->http()->get($this->url('$metadata'));
        if (! $response->successful()) {
            throw new RuntimeException(__('1C cavab vermədi: HTTP :s', ['s' => $response->status()]));
        }

        return __('1C OData əlçatandır');
    }

    public function customers(?string $since): Generator
    {
        yield from $this->catalog('customers');
    }

    public function items(?string $since): Generator
    {
        yield from $this->catalog('items');
    }

    public function orders(?string $since): Generator
    {
        $map = $this->mapping('orders');
        $filter = $map['filter'] ?? null;
        $dateField = $map['date_field'] ?? 'Date';
        // OData filters on the document date, not on when it was changed, so documents of the
        // last days are read again on every run to catch later corrections (unchanged ones are skipped).
        $from = $since !== null
            ? Carbon::parse($since)->subDays(max(0, (int) $this->connection->setting('orders_overlap_days', 7)))->format('Y-m-d\TH:i:s')
            : now()->subDays((int) $this->connection->setting('orders_days_back', 14))->format('Y-m-d\TH:i:s');
        $filter = trim(($filter ? "({$filter}) and " : '')."{$dateField} ge datetime'".substr(str_replace(' ', 'T', $from), 0, 19)."'");
        $warehouseMap = (array) $this->connection->setting('warehouse_map', []);

        foreach ($this->paged($map['entity'], $filter, $dateField) as $doc) {
            $order = ['_cursor' => $doc[$dateField] ?? null];
            foreach ($map['fields'] as $canonical => $field) {
                $order[$canonical] = $doc[$field] ?? null;
            }
            foreach (['order_date', 'delivery_date'] as $date) {
                if (! empty($order[$date])) {
                    $order[$date] = substr((string) $order[$date], 0, 10);
                }
                if (($order[$date] ?? null) === '0001-01-01') {
                    $order[$date] = null;
                }
            }
            $order['warehouse_code'] = isset($order['warehouse_external_id']) ? ($warehouseMap[$order['warehouse_external_id']] ?? null) : null;
            unset($order['warehouse_external_id']);

            $order['lines'] = [];
            foreach ($doc[$map['lines']] ?? [] as $row) {
                $line = [];
                foreach ($map['line_fields'] as $canonical => $field) {
                    $line[$canonical] = $row[$field] ?? null;
                }
                $order['lines'][] = array_filter($line, fn ($v) => $v !== null && $v !== '');
            }

            yield array_filter($order, fn ($v) => $v !== null && $v !== '');
        }
    }

    public function pushOrderResult(Order $order): bool
    {
        return false; // delivered through webhooks to a 1C HTTP service
    }

    // ------------------------------------------------------------------

    private function catalog(string $key): Generator
    {
        $map = $this->mapping($key);
        foreach ($this->paged($map['entity'], $map['filter'] ?? null, 'Code') as $row) {
            $out = [];
            foreach ($map['fields'] as $canonical => $field) {
                $value = $row[$field] ?? null;
                $out[$canonical] = is_string($value) ? trim($value) : $value;
            }
            yield array_filter($out, fn ($v) => $v !== null && $v !== '');
        }
    }

    /** @return Generator<int, array<string, mixed>> */
    private function paged(string $entity, ?string $filter, string $orderBy): Generator
    {
        $skip = 0;
        do {
            $query = array_filter([
                '$format' => 'json',
                '$top' => self::PAGE,
                '$skip' => $skip,
                '$orderby' => $orderBy,
                '$filter' => $filter,
            ], fn ($v) => $v !== null && $v !== '');

            $response = $this->http()->get($this->url($entity), $query);
            if (! $response->successful()) {
                throw new RuntimeException(__('1C xətası (:e): HTTP :s', ['e' => $entity, 's' => $response->status()]));
            }

            $rows = $response->json('value', []);
            foreach ($rows as $row) {
                yield $row;
            }
            $skip += self::PAGE;
        } while (count($rows) === self::PAGE);
    }

    private function mapping(string $key): array
    {
        $custom = $this->connection->setting("mapping.{$key}");

        return is_array($custom) && $custom !== [] ? array_replace_recursive(self::defaultMapping()[$key], $custom) : self::defaultMapping()[$key];
    }

    private function url(string $path): string
    {
        return rtrim((string) $this->connection->setting('base_url'), '/').'/'.$path;
    }

    private function http(): PendingRequest
    {
        $baseUrl = (string) $this->connection->setting('base_url');

        return Http::timeout(60)->acceptJson()->withoutRedirecting()
            ->withOptions(OutboundUrlGuard::pinnedOptions($baseUrl))
            ->withBasicAuth((string) $this->connection->setting('username'), (string) $this->connection->setting('password'));
    }
}
