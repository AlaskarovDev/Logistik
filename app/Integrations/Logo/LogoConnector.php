<?php

namespace App\Integrations\Logo;

use App\Integrations\ErpConnector;
use App\Integrations\ProvidesWaybills;
use App\Models\ErpConnection;
use App\Models\Order;
use App\Support\Http\OutboundUrlGuard;
use Closure;
use Generator;
use PDO;
use RuntimeException;

/**
 * Logo Tiger / Go / j-Guar (MSSQL) connector.
 *
 * Reads with SELECT queries (defaults below follow the standard Logo schema;
 * every query can be overridden per tenant in settings.queries.*). Queries
 * use {FIRM} / {PERIOD} placeholders (zero-padded: LG_015_01_ORFICHE) and the
 * :since parameter for incremental sync. Columns must be aliased to the
 * canonical payload names. Write-back is an optional, explicitly configured
 * parameterised statement (settings.writeback_sql).
 */
class LogoConnector implements ErpConnector, ProvidesWaybills
{
    private ?PDO $pdo = null;

    /** @param  (Closure(): PDO)|null  $pdoFactory  injected in tests */
    public function __construct(private ErpConnection $connection, private ?Closure $pdoFactory = null)
    {
    }

    public static function defaultQueries(): array
    {
        return [
            'customers' => <<<'SQL'
                SELECT C.LOGICALREF AS external_id, C.CODE AS code, C.DEFINITION_ AS name, C.TAXNR AS tax_id,
                       C.TELNRS1 AS phone, C.EMAILADDR AS email, C.INCHARGE AS contact_person,
                       LTRIM(RTRIM(ISNULL(C.ADDR1, '') + ' ' + ISNULL(C.ADDR2, ''))) AS address,
                       C.CITY AS city, C.TOWN AS district, C.LATITUTE AS lat, C.LONGITUDE AS lng,
                       CASE WHEN C.ACTIVE = 0 THEN 1 ELSE 0 END AS is_active,
                       ISNULL(C.CAPIBLOCK_MODIFIEDDATE, C.CAPIBLOCK_CREADEDDATE) AS _cursor
                FROM LG_{FIRM}_CLCARD C
                WHERE C.CARDTYPE <> 22
                  AND ISNULL(C.CAPIBLOCK_MODIFIEDDATE, C.CAPIBLOCK_CREADEDDATE) >= :since
                ORDER BY _cursor
                SQL,
            'items' => <<<'SQL'
                SELECT I.LOGICALREF AS external_id, I.CODE AS sku, I.NAME AS name, I.SPECODE AS category,
                       I.PRODUCERCODE AS brand, U.CODE AS unit, IU.GROSSWEIGHT AS weight_kg, IU.GROSSVOLUME AS volume_m3,
                       (SELECT TOP 1 B.BARCODE FROM LG_{FIRM}_UNITBARCODE B WHERE B.ITEMREF = I.LOGICALREF AND B.UNITLINEREF = IU.UNITLINEREF) AS barcode,
                       CASE WHEN I.ACTIVE = 0 THEN 1 ELSE 0 END AS is_active,
                       ISNULL(I.CAPIBLOCK_MODIFIEDDATE, I.CAPIBLOCK_CREADEDDATE) AS _cursor
                FROM LG_{FIRM}_ITEMS I
                LEFT JOIN LG_{FIRM}_ITMUNITA IU ON IU.ITEMREF = I.LOGICALREF AND IU.LINENR = 1
                LEFT JOIN LG_{FIRM}_UNITSETL U ON U.LOGICALREF = IU.UNITLINEREF
                WHERE I.CARDTYPE IN (1, 2, 3, 4, 10, 11, 12, 13)
                  AND ISNULL(I.CAPIBLOCK_MODIFIEDDATE, I.CAPIBLOCK_CREADEDDATE) >= :since
                ORDER BY _cursor
                SQL,
            // Alternative units: one sub-unit = CONVFACT2 / CONVFACT1 base units.
            'item_units' => <<<'SQL'
                SELECT IU.ITEMREF AS item_external_id, U.CODE AS unit,
                       CASE WHEN IU.CONVFACT1 = 0 THEN 1 ELSE IU.CONVFACT2 / IU.CONVFACT1 END AS factor,
                       IU.GROSSWEIGHT AS weight_kg, IU.GROSSVOLUME AS volume_m3,
                       (SELECT TOP 1 B.BARCODE FROM LG_{FIRM}_UNITBARCODE B WHERE B.ITEMREF = IU.ITEMREF AND B.UNITLINEREF = IU.UNITLINEREF) AS barcode
                FROM LG_{FIRM}_ITMUNITA IU
                JOIN LG_{FIRM}_UNITSETL U ON U.LOGICALREF = IU.UNITLINEREF
                WHERE IU.LINENR > 1
                SQL,
            // One row per order line; approved (STATUS = 4), not cancelled sales orders.
            'orders' => <<<'SQL'
                SELECT O.LOGICALREF AS external_id, O.FICHENO AS number, O.DATE_ AS order_date,
                       C.CODE AS customer_code, C.DEFINITION_ AS customer_name,
                       O.SOURCEINDEX AS warehouse_nr, O.GENEXP1 AS notes,
                       O.DOCTRACKINGNR AS region_code, S.CODE AS salesman_code,
                       L.LOGICALREF AS line_external_id, L.LINENO_ AS line_no, I.CODE AS sku, I.NAME AS item_name,
                       U.CODE AS unit, L.AMOUNT AS quantity, L.PRICE AS unit_price, L.LINENET AS amount,
                       O.CAPIBLOCK_MODIFIEDDATE AS _cursor
                FROM LG_{FIRM}_{PERIOD}_ORFICHE O
                JOIN LG_{FIRM}_{PERIOD}_ORFLINE L ON L.ORDFICHEREF = O.LOGICALREF AND L.LINETYPE = 0
                JOIN LG_{FIRM}_CLCARD C ON C.LOGICALREF = O.CLIENTREF
                JOIN LG_{FIRM}_ITEMS I ON I.LOGICALREF = L.STOCKREF
                LEFT JOIN LG_{FIRM}_UNITSETL U ON U.LOGICALREF = L.UOMREF
                LEFT JOIN LG_SLSMAN S ON S.LOGICALREF = O.SALESMANREF
                WHERE O.TRCODE = 1 AND O.STATUS = 4 AND O.CANCELLED = 0
                  AND ISNULL(O.CAPIBLOCK_MODIFIEDDATE, O.CAPIBLOCK_CREADEDDATE) >= :since
                ORDER BY O.LOGICALREF, L.LINENO_
                SQL,
            // Dispatch documents (irsaliyə, TRCODE 8) created from orders; {REFS} = order LOGICALREFs.
            'waybills' => <<<'SQL'
                SELECT DISTINCT L.ORDFICHEREF AS order_external_id, F.FICHENO AS waybill_no
                FROM LG_{FIRM}_{PERIOD}_STLINE L
                JOIN LG_{FIRM}_{PERIOD}_STFICHE F ON F.LOGICALREF = L.STFICHEREF
                WHERE F.TRCODE = 8 AND F.CANCELLED = 0 AND L.ORDFICHEREF IN ({REFS})
                SQL,
        ];
    }

    public function test(): string
    {
        $row = $this->pdo()->query('SELECT @@VERSION AS v')->fetch(PDO::FETCH_ASSOC);

        return mb_substr((string) ($row['v'] ?? 'OK'), 0, 120);
    }

    public function customers(?string $since): Generator
    {
        foreach ($this->rows('customers', $since) as $row) {
            yield $this->clean($row) + ['_cursor' => $row['_cursor'] ?? null];
        }
    }

    public function items(?string $since): Generator
    {
        $units = [];
        if ($this->query('item_units') !== null) {
            foreach ($this->rows('item_units', null, withSince: false) as $u) {
                $units[(string) $u['item_external_id']][] = array_filter([
                    'unit' => trim((string) $u['unit']),
                    'factor' => (float) $u['factor'] ?: 1.0,
                    'barcode' => $u['barcode'] ?? null,
                    'weight_kg' => isset($u['weight_kg']) ? (float) $u['weight_kg'] : null,
                    'volume_m3' => isset($u['volume_m3']) ? (float) $u['volume_m3'] : null,
                ], fn ($v) => $v !== null && $v !== '');
            }
        }

        foreach ($this->rows('items', $since) as $row) {
            $item = $this->clean($row);
            $extra = $units[(string) ($row['external_id'] ?? '')] ?? [];
            if ($extra !== []) {
                $item['units'] = $extra;
            }
            yield $item + ['_cursor' => $row['_cursor'] ?? null];
        }
    }

    public function orders(?string $since): Generator
    {
        $warehouseMap = (array) $this->connection->setting('warehouse_map', []);
        $current = null;

        foreach ($this->rows('orders', $since) as $row) {
            $id = (string) $row['external_id'];
            if ($current !== null && $current['external_id'] !== $id) {
                yield $current;
                $current = null;
            }

            if ($current === null) {
                $nr = isset($row['warehouse_nr']) ? (string) $row['warehouse_nr'] : null;
                $current = array_filter([
                    'external_id' => $id,
                    'number' => isset($row['number']) ? trim((string) $row['number']) : null,
                    'order_date' => isset($row['order_date']) ? substr((string) $row['order_date'], 0, 10) : null,
                    'delivery_date' => isset($row['delivery_date']) ? substr((string) $row['delivery_date'], 0, 10) : null,
                    'customer_code' => trim((string) $row['customer_code']),
                    'warehouse_code' => $nr !== null ? ($warehouseMap[$nr] ?? null) : ($row['warehouse_code'] ?? null),
                    'payment_method' => $row['payment_method'] ?? null,
                    'region_code' => isset($row['region_code']) ? trim((string) $row['region_code']) ?: null : null,
                    'salesman_code' => isset($row['salesman_code']) ? trim((string) $row['salesman_code']) ?: null : null,
                    'notes' => isset($row['notes']) ? trim((string) $row['notes']) ?: null : null,
                    '_cursor' => $row['_cursor'] ?? null,
                ], fn ($v) => $v !== null && $v !== '') + ['lines' => []];
            }

            $current['lines'][] = array_filter([
                'external_line_id' => isset($row['line_external_id']) ? (string) $row['line_external_id'] : null,
                'line_no' => isset($row['line_no']) ? (int) $row['line_no'] : null,
                'sku' => trim((string) $row['sku']),
                'name' => isset($row['item_name']) ? trim((string) $row['item_name']) : null,
                'unit' => isset($row['unit']) ? trim((string) $row['unit']) : null,
                'quantity' => (float) $row['quantity'],
                'unit_price' => isset($row['unit_price']) ? (float) $row['unit_price'] : null,
                'amount' => isset($row['amount']) ? (float) $row['amount'] : null,
            ], fn ($v) => $v !== null && $v !== '');
        }

        if ($current !== null) {
            yield $current;
        }
    }

    public function waybills(array $externalIds): array
    {
        $refs = array_values(array_unique(array_filter(array_map('intval', $externalIds))));
        $sql = $this->query('waybills');
        if ($refs === [] || $sql === null) {
            return [];
        }
        $this->assertReadOnly($sql);

        $found = [];
        foreach (array_chunk($refs, 500) as $chunk) {
            $statement = $this->pdo()->query(str_replace('{REFS}', implode(',', $chunk), $this->placeholders($sql)));
            while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
                $row = array_change_key_case($row, CASE_LOWER);
                $found[(string) $row['order_external_id']] = trim((string) $row['waybill_no']);
            }
        }

        return $found;
    }

    public function pushOrderResult(Order $order): bool
    {
        $sql = $this->connection->setting('writeback_sql');
        if (blank($sql) || $order->source !== $this->connection->source || $order->external_id === null) {
            return false;
        }

        $params = [
            'external_id' => $order->external_id,
            'number' => $order->number,
            'status' => $order->status->value,
            'delivered_at' => $order->delivered_at?->format('Y-m-d H:i:s'),
            'reason_code' => $order->failedReason?->code,
            'trip_number' => $order->trip?->number,
            'driver_code' => $order->trip?->driver?->code,
        ];
        $statement = $this->pdo()->prepare($this->placeholders($sql));
        // Bind only the parameters the configured statement actually uses.
        foreach ($params as $name => $value) {
            if (str_contains($sql, ':'.$name)) {
                $statement->bindValue(':'.$name, $value);
            }
        }
        $statement->execute();

        return true;
    }

    // ------------------------------------------------------------------

    private function query(string $key): ?string
    {
        $custom = $this->connection->setting("queries.{$key}");

        return filled($custom) ? $custom : (self::defaultQueries()[$key] ?? null);
    }

    /** @return Generator<int, array<string, mixed>> */
    private function rows(string $key, ?string $since, bool $withSince = true): Generator
    {
        $sql = $this->query($key);
        if ($sql === null) {
            return;
        }
        $this->assertReadOnly($sql);

        $statement = $this->pdo()->prepare($this->placeholders($sql));
        if ($withSince && str_contains($sql, ':since')) {
            $statement->bindValue(':since', $since ?? '1900-01-01 00:00:00');
        }
        $statement->execute();

        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            yield array_change_key_case($row, CASE_LOWER);
        }
    }

    private function placeholders(string $sql): string
    {
        $firm = str_pad((string) (int) $this->connection->setting('firm', 1), 3, '0', STR_PAD_LEFT);
        $period = str_pad((string) (int) $this->connection->setting('period', 1), 2, '0', STR_PAD_LEFT);

        return str_replace(['{FIRM}', '{PERIOD}'], [$firm, $period], $sql);
    }

    private function assertReadOnly(string $sql): void
    {
        $normalized = strtoupper(preg_replace('/\s+/', ' ', $sql));
        if (! preg_match('/^\s*(WITH|SELECT)\b/', $normalized)
            || preg_match('/\b(INSERT|UPDATE|DELETE|MERGE|DROP|ALTER|CREATE|TRUNCATE|EXEC|EXECUTE|GRANT|REVOKE|OPENROWSET|OPENDATASOURCE|XP_\w+|SP_\w+)\b/', $normalized)
            || str_contains($sql, ';')) {
            throw new RuntimeException(__('Oxuma sorğusu yalnız bir SELECT ola bilər.'));
        }
    }

    /** Canonical payload: trimmed strings, numeric coords, no Logo-only fields. */
    private function clean(array $row): array
    {
        unset($row['_cursor']);
        foreach ($row as $key => $value) {
            if (is_string($value)) {
                $row[$key] = trim($value);
            }
        }
        foreach (['lat', 'lng', 'weight_kg', 'volume_m3'] as $num) {
            if (isset($row[$num])) {
                $row[$num] = (float) $row[$num] ?: null;
            }
        }
        if (isset($row['external_id'])) {
            $row['external_id'] = (string) $row['external_id'];
        }
        if (isset($row['is_active'])) {
            $row['is_active'] = (bool) $row['is_active'];
        }

        return array_filter($row, fn ($v) => $v !== null && $v !== '');
    }

    private function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        if ($this->pdoFactory !== null) {
            return $this->pdo = ($this->pdoFactory)();
        }

        $host = (string) $this->connection->setting('host');
        $port = (int) $this->connection->setting('port', 1433);
        $host = OutboundUrlGuard::resolveHost($host, $port); // no internal targets in SaaS; connect to the validated IP

        $database = (string) $this->connection->setting('database');
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15];

        if (in_array('sqlsrv', PDO::getAvailableDrivers(), true)) {
            $encrypt = $this->connection->setting('encrypt', true) ? 'yes' : 'no';
            $trust = $this->connection->setting('trust_server_certificate', true) ? 'yes' : 'no';
            $dsn = "sqlsrv:Server={$host},{$port};Database={$database};Encrypt={$encrypt};TrustServerCertificate={$trust};LoginTimeout=15";
            $options[PDO::SQLSRV_ATTR_ENCODING] = PDO::SQLSRV_ENCODING_UTF8;
        } elseif (in_array('dblib', PDO::getAvailableDrivers(), true)) {
            $dsn = "dblib:host={$host}:{$port};dbname={$database};charset=UTF-8";
        } else {
            throw new RuntimeException(__('Serverdə MSSQL PDO drayveri (sqlsrv / dblib) quraşdırılmayıb.'));
        }

        return $this->pdo = new PDO($dsn, (string) $this->connection->setting('username'), (string) $this->connection->setting('password'), $options);
    }
}
