<?php

namespace App\Integrations;

use App\Enums\OrderStatus;
use App\Integrations\Logo\LogoConnector;
use App\Integrations\OneC\OneCConnector;
use App\Models\ErpConnection;
use App\Models\IntegrationLog;
use App\Models\Order;
use App\Services\MasterDataService;
use App\Services\Orders\OrderLockedException;
use App\Services\Orders\OrderService;
use App\Support\Validation\PayloadRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Pulls customers → items → orders from an ERP connection through the same
 * services and validation as the REST API, keeps a cursor per entity, and
 * pushes final delivery results back when enabled.
 */
class ErpSyncService
{
    private const MAX_LOGGED_ERRORS = 50;

    public function __construct(private MasterDataService $masterData, private OrderService $orders)
    {
    }

    public function connector(ErpConnection $connection): ErpConnector
    {
        return match ($connection->driver) {
            'logo_sql' => new LogoConnector($connection),
            'onec_odata' => new OneCConnector($connection),
            default => throw new InvalidArgumentException("Unknown ERP driver {$connection->driver}"),
        };
    }

    /** @return array<string, array{created: int, updated: int, skipped: int, failed: int}> */
    public function sync(ErpConnection $connection, ?ErpConnector $connector = null): array
    {
        $connector ??= $this->connector($connection);
        $entities = $connection->sync_entities ?: array_keys(ErpConnection::ENTITIES);
        $summary = [];
        $started = microtime(true);

        try {
            foreach (['customers', 'items', 'orders'] as $entity) {
                if (in_array($entity, $entities, true)) {
                    $summary[$entity] = $this->syncEntity($connection, $connector, $entity);
                }
            }
            if ($connection->push_results) {
                $summary['results'] = $this->pushResults($connection, $connector);
            }

            $failed = array_sum(array_column($summary, 'failed'));
            $connection->forceFill(['last_sync_at' => now(), 'last_status' => $failed ? 'partial' : 'ok', 'last_error' => null])->save();
            $this->log($connection, 'erp.sync', $failed ? 'error' : 'ok', json_encode($summary), (int) ((microtime(true) - $started) * 1000));
        } catch (Throwable $e) {
            report($e);
            $connection->forceFill(['last_sync_at' => now(), 'last_status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 1000)])->save();
            $this->log($connection, 'erp.sync', 'error', mb_substr($e->getMessage(), 0, 1000), (int) ((microtime(true) - $started) * 1000));
        }

        return $summary;
    }

    private function syncEntity(ErpConnection $connection, ErpConnector $connector, string $entity): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $cursor = $connection->cursor($entity);
        $maxCursor = $cursor;
        $source = $connection->source;
        $errors = 0;

        $rows = match ($entity) {
            'customers' => $connector->customers($cursor),
            'items' => $connector->items($cursor),
            'orders' => $connector->orders($cursor),
        };

        foreach ($rows as $row) {
            $rowCursor = isset($row['_cursor']) ? (string) $row['_cursor'] : null;
            unset($row['_cursor']);

            try {
                $hash = $entity === 'orders' ? hash('sha256', json_encode($row)) : null;
                if ($hash !== null && isset($row['external_id'])
                    && Order::query()->fromSource($source, (string) $row['external_id'])->where('sync_hash', $hash)->exists()) {
                    $stats['skipped']++; // read again, nothing changed in the ERP

                    continue;
                }
                [$model, $created] = DB::transaction(fn () => match ($entity) {
                    'customers' => $this->masterData->upsertCustomer(Validator::make($row, PayloadRules::customer())->validate(), $source),
                    'items' => $this->masterData->upsertItem(Validator::make($row, PayloadRules::item())->validate(), $source),
                    'orders' => $this->orders->upsert(Validator::make($row, PayloadRules::order())->validate(), $source, 'connector'),
                });
                if ($hash !== null) {
                    $model->forceFill(['sync_hash' => $hash])->saveQuietly();
                }
                $stats[$created ? 'created' : 'updated']++;
            } catch (OrderLockedException) {
                $stats['skipped']++; // already planned / delivering: the ERP copy no longer wins
            } catch (ValidationException $e) {
                $stats['failed']++;
                if ($errors++ < self::MAX_LOGGED_ERRORS) {
                    $this->log($connection, "erp.{$entity}", 'error', collect($e->errors())->flatten()->implode(' '), null, $row['external_id'] ?? $row['code'] ?? $row['sku'] ?? null, $row);
                }
            }

            if ($rowCursor !== null && ($maxCursor === null || strcmp($rowCursor, $maxCursor) > 0)) {
                $maxCursor = $rowCursor;
            }
        }

        if ($maxCursor !== $cursor) {
            $connection->forceFill(['cursors' => array_merge($connection->cursors ?? [], [$entity => $maxCursor])])->save();
        }

        return $stats;
    }

    /**
     * Pull waybill (irsaliyə) numbers for ERP orders from every connection
     * that can provide them.
     *
     * @param  iterable<Order>  $orders
     * @return array{matched: int, missing: int, supported: bool}
     */
    public function refreshWaybills(iterable $orders): array
    {
        $bySource = collect($orders)->filter(fn (Order $o) => $o->external_id !== null)->groupBy('source');
        $stats = ['matched' => 0, 'missing' => 0, 'supported' => false];

        foreach (ErpConnection::query()->where('is_active', true)->whereIn('source', $bySource->keys())->get() as $connection) {
            $connector = $this->connector($connection);
            if (! $connector instanceof ProvidesWaybills) {
                continue;
            }
            $stats['supported'] = true;
            $orders = $bySource->get($connection->source)->keyBy('external_id');
            try {
                $found = array_intersect_key($connector->waybills($orders->keys()->all()), $orders->all());
            } catch (Throwable $e) {
                $this->log($connection, 'waybills', 'error', $e->getMessage());
                throw $e;
            }
            $this->orders->setWaybills($found, $connection->source);
            $stats['matched'] += count($found);
            $stats['missing'] += $orders->count() - count($found);
            $this->log($connection, 'waybills', 'ok', count($found).' / '.$orders->count());
        }

        return $stats;
    }

    private function pushResults(ErpConnection $connection, ErpConnector $connector): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $final = [OrderStatus::Delivered, OrderStatus::PartiallyDelivered, OrderStatus::Failed, OrderStatus::Cancelled, OrderStatus::Returned];

        Order::query()->with(['trip.driver', 'failedReason'])
            ->where('source', $connection->source)->whereNotNull('external_id')
            ->whereIn('status', array_map(fn ($s) => $s->value, $final))
            ->where(fn ($q) => $q->whereNull('erp_synced_at')->orWhereColumn('erp_synced_at', '<', 'updated_at'))
            ->orderBy('id')->limit(500)->get()
            ->each(function (Order $order) use ($connection, $connector, &$stats) {
                try {
                    if ($connector->pushOrderResult($order)) {
                        $order->forceFill(['erp_synced_at' => now()])->saveQuietly();
                        $stats['updated']++;
                    } else {
                        $stats['skipped']++;
                    }
                } catch (Throwable $e) {
                    $stats['failed']++;
                    $this->log($connection, 'erp.push_result', 'error', mb_substr($e->getMessage(), 0, 500), null, $order->external_id);
                }
            });

        return $stats;
    }

    private function log(ErpConnection $connection, string $action, string $status, ?string $message, ?int $ms = null, ?string $externalId = null, ?array $payload = null): void
    {
        IntegrationLog::record([
            'direction' => str_contains($action, 'push') ? 'outbound' : 'inbound',
            'channel' => 'connector',
            'action' => $action,
            'entity' => $connection->driver,
            'external_id' => $externalId,
            'status' => $status,
            'duration_ms' => $ms,
            'message' => $message ? "[{$connection->name}] {$message}" : $connection->name,
            'payload' => $payload,
        ]);
    }
}
