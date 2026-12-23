<?php

namespace App\Services\Import;

use App\Models\ImportJob;
use App\Services\MasterDataService;
use App\Services\Orders\OrderService;
use App\Support\Validation\PayloadRules;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Throwable;

/**
 * Excel / CSV import for customers, items, warehouses and orders. Column
 * headers are matched loosely (Azerbaijani, Russian, English or the API
 * field name). Every row goes through the same validation as the API.
 */
class ImportService
{
    public const TYPES = ['customers', 'items', 'warehouses', 'orders'];

    private const MAX_ERRORS = 500;

    private const MAX_ROWS = 20000;

    public function __construct(private MasterDataService $masterData, private OrderService $orders)
    {
    }

    public static function typeLabels(): array
    {
        return [
            'customers' => __('Müştərilər'),
            'items' => __('Məhsullar'),
            'warehouses' => __('Anbarlar'),
            'orders' => __('Sifarişlər (hər sətir = sifariş sətri)'),
        ];
    }

    /**
     * field => [template header, ...aliases]
     *
     * @return array<string, list<string>>
     */
    public static function columns(string $type): array
    {
        return match ($type) {
            'customers' => [
                'code' => ['Kod', 'müştəri kodu', 'код', 'customer code'],
                'name' => ['Ad', 'müştəri', 'название', 'наименование', 'customer'],
                'external_id' => ['ERP ID', 'xarici id', 'logicalref'],
                'legal_name' => ['Hüquqi ad', 'юр. название'],
                'tax_id' => ['VÖEN', 'voen', 'инн', 'tax id'],
                'phone' => ['Telefon', 'телефон'],
                'email' => ['E-poçt', 'email', 'почта'],
                'contact_person' => ['Əlaqə şəxsi', 'контакт'],
                'address' => ['Ünvan', 'адрес'],
                'city' => ['Şəhər', 'город'],
                'district' => ['Rayon', 'район'],
                'lat' => ['Enlik (lat)', 'latitude', 'enlik', 'широта'],
                'lng' => ['Uzunluq (lng)', 'longitude', 'lon', 'uzunluq', 'долгота'],
                'delivery_days' => ['Çatdırılma günləri (1-7)', 'günlər', 'дни доставки'],
                'window_from' => ['Qəbul saatı: başlanğıc', 'saat başlanğıc', 'с'],
                'window_to' => ['Qəbul saatı: son', 'saat son', 'по'],
                'service_minutes' => ['Xidmət müddəti (dəq)', 'xidmət dəq'],
                'payment_terms' => ['Ödəniş şərti (cash/credit)', 'ödəniş'],
                'credit_limit' => ['Kredit limiti', 'лимит'],
                'notes' => ['Qeyd', 'примечание'],
                'region_code' => ['Region kodu', 'region', 'регион'],
                'salesman_code' => ['Satış nümayəndəsi kodu', 'sat. nüm.', 'торговый представитель'],
            ],
            'items' => [
                'sku' => ['Kod (SKU)', 'kod', 'артикул', 'код'],
                'name' => ['Ad', 'məhsul', 'наименование', 'название'],
                'external_id' => ['ERP ID', 'xarici id', 'logicalref'],
                'barcode' => ['Barkod', 'штрихкод', 'ean'],
                'category' => ['Kateqoriya', 'категория', 'qrup'],
                'brand' => ['Brend', 'марка', 'бренд'],
                'unit' => ['Vahid', 'ед', 'единица'],
                'weight_kg' => ['Çəki (kq)', 'çəki', 'вес'],
                'volume_m3' => ['Həcm (m3)', 'həcm', 'объем'],
                'price' => ['Qiymət', 'цена'],
                'vat_rate' => ['ƏDV %', 'ндс'],
                'track_lots' => ['Partiya izlənir', 'lot'],
                'track_expiry' => ['Son istifadə tarixi izlənir', 'expiry'],
                'shelf_life_days' => ['Saxlama müddəti (gün)', 'срок годности'],
                'requires_cold' => ['Soyuducu tələb edir', 'холод'],
                'qty_per_pallet' => ['Bir paletdə (əsas vahid)', 'на паллете'],
            ],
            'warehouses' => [
                'code' => ['Kod', 'код'],
                'name' => ['Ad', 'название'],
                'external_id' => ['ERP ID', 'xarici id'],
                'type' => ['Növ', 'тип'],
                'address' => ['Ünvan', 'адрес'],
                'city' => ['Şəhər', 'город'],
                'lat' => ['Enlik (lat)', 'latitude'],
                'lng' => ['Uzunluq (lng)', 'longitude'],
                'phone' => ['Telefon', 'телефон'],
                'manager_name' => ['Məsul şəxs', 'менеджер'],
            ],
            'orders' => [
                'order_external_id' => ['Sifariş ERP ID', 'xarici id', 'order id'],
                'order_number' => ['Sifariş nömrəsi', 'nömrə', 'номер', 'fiş no', 'ficheno'],
                'customer_code' => ['Müştəri kodu', 'müştəri', 'код клиента'],
                'customer_name' => ['Müştəri adı', 'клиент'],
                'customer_address' => ['Müştəri ünvanı', 'адрес'],
                'delivery_date' => ['Çatdırılma tarixi', 'tarix', 'дата доставки'],
                'warehouse_code' => ['Anbar kodu', 'anbar', 'склад'],
                'payment_method' => ['Ödəniş (credit/cash/card/transfer/prepaid)', 'ödəniş'],
                'notes' => ['Qeyd', 'примечание'],
                'sku' => ['Məhsul kodu', 'sku', 'артикул'],
                'item_name' => ['Məhsul adı', 'наименование'],
                'unit' => ['Vahid', 'ед'],
                'quantity' => ['Miqdar', 'say', 'количество'],
                'unit_price' => ['Qiymət', 'цена'],
                'order_type' => ['Tip (delivery/return)', 'tip', 'тип'],
                'waybill_no' => ['Təhvil-təslim sənədi', 'Təhvil-təslim sənədi №', 'İrsaliyə nömrəsi', 'irsaliyə', 'накладная'],
                'region_code' => ['Region kodu', 'region', 'регион'],
                'salesman_code' => ['Satış nümayəndəsi kodu', 'sat. nüm.', 'торговый представитель'],
                'order_date' => ['Sifariş tarixi', 'дата заказа'],
            ],
        };
    }

    public function writeTemplate(string $type, string $path): void
    {
        $writer = new XlsxWriter;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(array_map(fn ($c) => $c[0], self::columns($type))));
        $writer->addRow(Row::fromValues(array_values(self::example($type))));
        $writer->close();
    }

    public function run(ImportJob $job, string $absolutePath): void
    {
        $job->forceFill(['status' => 'processing', 'started_at' => now()])->save();

        try {
            $rows = $this->readRows($absolutePath, $job->original_name, $job->type);
            $records = $job->type === 'orders' ? $this->groupOrders($rows) : $rows;
            $counts = ['total_rows' => count($rows), 'created_count' => 0, 'updated_count' => 0, 'failed_count' => 0];
            $errors = [];

            $process = function () use ($records, $job, &$counts, &$errors) {
                foreach ($records as $record) {
                    try {
                        [, $created] = DB::transaction(fn () => $this->importRecord($job->type, $record['data']));
                        $counts[$created ? 'created_count' : 'updated_count']++;
                    } catch (ValidationException $e) {
                        $counts['failed_count']++;
                        $this->pushError($errors, $record['rows'], collect($e->errors())->flatten()->implode(' '));
                    } catch (Throwable $e) {
                        report($e);
                        $counts['failed_count']++;
                        $this->pushError($errors, $record['rows'], $e instanceof \RuntimeException && ! $e instanceof \PDOException ? $e->getMessage() : __('Daxili xəta'));
                    }
                }
            };

            if ($job->dry_run) {
                // Validate and simulate everything, then roll it back.
                DB::beginTransaction();
                try {
                    $process();
                } finally {
                    DB::rollBack();
                }
            } else {
                $process();
            }

            $job->forceFill($counts + ['status' => 'completed', 'errors' => $errors, 'finished_at' => now()])->save();
        } catch (Throwable $e) {
            report($e);
            $job->forceFill(['status' => 'failed', 'errors' => [['row' => null, 'message' => $e->getMessage()]], 'finished_at' => now()])->save();
        }
    }

    /** @return array{0: mixed, 1: bool} */
    private function importRecord(string $type, array $data): array
    {
        $source = 'excel';

        return match ($type) {
            'customers' => $this->masterData->upsertCustomer(Validator::make($data, PayloadRules::customer())->validate(), $source),
            'items' => $this->masterData->upsertItem(Validator::make($data, PayloadRules::item())->validate(), $source),
            'warehouses' => $this->masterData->upsertWarehouse(Validator::make($data, PayloadRules::warehouse())->validate(), $source),
            'orders' => $this->orders->upsert(Validator::make($data, PayloadRules::order())->validate(), $source, 'import', auth()->id()),
        };
    }

    /**
     * @return list<array{rows: list<int>, data: array<string, mixed>}>
     */
    private function readRows(string $path, string $originalName, string $type): array
    {
        $isCsv = Str::endsWith(Str::lower($originalName), ['.csv', '.txt']);
        if ($isCsv) {
            $options = new CsvOptions;
            $firstLine = (string) fgets(fopen($path, 'r'));
            $options->FIELD_DELIMITER = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
            $reader = new CsvReader($options);
        } else {
            $reader = new XlsxReader;
        }

        $reader->open($path);
        $map = null;
        $out = [];
        $columns = self::columns($type);

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $index => $row) {
                $values = $row->toArray();
                if ($map === null) {
                    $map = $this->mapHeader($values, $columns);
                    continue;
                }
                if (count(array_filter($values, fn ($v) => $v !== null && $v !== '')) === 0) {
                    continue;
                }

                $data = [];
                foreach ($map as $col => $field) {
                    $data[$field] = $this->normalizeValue($field, $values[$col] ?? null);
                }
                $out[] = ['rows' => [$index], 'data' => array_filter($data, fn ($v) => $v !== null && $v !== '')];
                if (count($out) > self::MAX_ROWS) {
                    $reader->close();
                    throw new \RuntimeException(__('Faylda :n sətirdən çox məlumat var; faylı hissələrə bölün.', ['n' => self::MAX_ROWS]));
                }
            }
            break; // first sheet only
        }
        $reader->close();

        if ($map === null || $map === []) {
            throw new \RuntimeException(__('Faylda tanınan sütun başlığı tapılmadı. Şablondan istifadə edin.'));
        }

        return $out;
    }

    /** Order rows are lines: group them by order id / number into payloads. */
    private function groupOrders(array $rows): array
    {
        $orders = [];
        foreach ($rows as $row) {
            $d = $row['data'];
            $key = $d['order_external_id'] ?? $d['order_number'] ?? ('row-'.$row['rows'][0]);
            if (! isset($orders[$key])) {
                $customer = array_filter([
                    'code' => $d['customer_code'] ?? null,
                    'name' => $d['customer_name'] ?? null,
                    'address' => $d['customer_address'] ?? null,
                ]);
                $orders[$key] = ['rows' => [], 'data' => array_filter([
                    'external_id' => $d['order_external_id'] ?? null,
                    'number' => $d['order_number'] ?? null,
                    'customer' => $customer ?: null,
                    'customer_code' => isset($customer['name']) ? null : ($d['customer_code'] ?? null),
                    'delivery_date' => $d['delivery_date'] ?? null,
                    'warehouse_code' => $d['warehouse_code'] ?? null,
                    'payment_method' => $d['payment_method'] ?? null,
                    'notes' => $d['notes'] ?? null,
                    'type' => isset($d['order_type']) ? strtolower(trim($d['order_type'])) : null,
                    'waybill_no' => $d['waybill_no'] ?? null,
                    'region_code' => $d['region_code'] ?? null,
                    'salesman_code' => $d['salesman_code'] ?? null,
                    'order_date' => $d['order_date'] ?? null,
                    'lines' => [],
                ], fn ($v) => $v !== null)];
            }
            $orders[$key]['rows'][] = $row['rows'][0];
            $orders[$key]['data']['lines'][] = array_filter([
                'sku' => $d['sku'] ?? null,
                'name' => $d['item_name'] ?? null,
                'unit' => $d['unit'] ?? null,
                'quantity' => $d['quantity'] ?? null,
                'unit_price' => $d['unit_price'] ?? null,
            ], fn ($v) => $v !== null);
        }

        return array_values($orders);
    }

    /** @return array<int, string> column index => field */
    private function mapHeader(array $header, array $columns): array
    {
        $lookup = [];
        foreach ($columns as $field => $aliases) {
            foreach ([$field, ...$aliases] as $alias) {
                $lookup[$this->normalizeHeader($alias)] ??= $field;
            }
        }

        $map = [];
        foreach ($header as $index => $title) {
            $key = $this->normalizeHeader((string) $title);
            if ($key !== '' && isset($lookup[$key]) && ! in_array($lookup[$key], $map, true)) {
                $map[$index] = $lookup[$key];
            }
        }

        return $map;
    }

    private function normalizeHeader(string $value): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim($value)));
    }

    private function normalizeValue(string $field, mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return in_array($field, ['window_from', 'window_to'], true) ? $value->format('H:i') : $value->format('Y-m-d');
        }
        if (is_string($value)) {
            $value = trim($value);
        }
        if ($value === '' || $value === null) {
            return null;
        }

        return match (true) {
            in_array($field, ['track_lots', 'track_expiry', 'track_serials', 'is_active', 'requires_cold'], true) => in_array(mb_strtolower((string) $value), ['1', 'bəli', 'beli', 'yes', 'true', 'да', '+'], true),
            $field === 'delivery_days' => array_values(array_filter(array_map('intval', preg_split('/[^0-9]+/', (string) $value)))),
            in_array($field, ['window_from', 'window_to'], true) => is_numeric($value)
                ? sprintf('%02d:%02d', intdiv((int) round((float) $value * 1440), 60), ((int) round((float) $value * 1440)) % 60)
                : substr((string) $value, 0, 5),
            in_array($field, ['lat', 'lng', 'weight_kg', 'volume_m3', 'price', 'quantity', 'unit_price', 'credit_limit', 'vat_rate'], true) => is_numeric(str_replace(',', '.', (string) $value)) ? (float) str_replace(',', '.', (string) $value) : $value,
            in_array($field, ['code', 'sku', 'customer_code', 'order_number', 'order_external_id', 'external_id', 'warehouse_code', 'barcode', 'tax_id', 'phone', 'waybill_no', 'region_code', 'salesman_code'], true) => is_float($value) && floor($value) == $value ? (string) (int) $value : (string) $value,
            default => $value,
        };
    }

    private function pushError(array &$errors, array $rows, string $message): void
    {
        if (count($errors) < self::MAX_ERRORS) {
            $errors[] = ['row' => implode(', ', array_map(fn ($r) => $r, $rows)), 'message' => $message];
        }
    }

    private static function example(string $type): array
    {
        return match ($type) {
            'customers' => ['C-0001', 'Bravo Market #12', '1024', 'Bravo MMC', '1234567891', '+994501234567', '', 'Elvin M.', 'Nizami küç. 10', 'Bakı', 'Nəsimi', 40.4093, 49.8671, '1,3,5', '09:00', '18:00', 10, 'credit', 5000, '', 'LL', '741'],
            'items' => ['SKU-001', 'Su 0.5L', '5501', '4760000000011', 'İçkilər', 'Sirab', 'ədəd', 0.52, 0.0006, 0.45, 18, '0', '1', 365],
            'warehouses' => ['MAIN', 'Mərkəzi anbar', '1', 'distribution', 'Bakı, Binəqədi', 'Bakı', 40.45, 49.83, '', 'Anar Q.'],
            'orders' => ['ORF-1001', 'S-000123', 'C-0001', 'Bravo Market #12', 'Nizami küç. 10', now()->addDay()->format('Y-m-d'), 'MAIN', 'credit', '', 'SKU-001', 'Su 0.5L', 'ədəd', 24, 0.45, 'delivery', '', 'LL', '741', now()->format('Y-m-d')],
        };
    }
}
