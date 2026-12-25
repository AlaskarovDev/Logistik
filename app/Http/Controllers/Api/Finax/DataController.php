<?php

namespace App\Http\Controllers\Api\Finax;

use App\Enums\OrderStatus;
use App\Enums\TripStatus;
use App\Http\Controllers\Api\V1\ApiController;
use App\Models\ApiClient;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProofOfDelivery;
use App\Models\Trip;
use App\Models\TripStop;
use App\Models\Wms\Receipt;
use App\Services\DriverAccountService;
use App\Services\Orders\OrderService;
use App\Services\Routing\PlanningException;
use App\Services\Routing\PlanningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use OverflowException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What the Finax ERP exchanges with its logistics module besides the general
 * /api/v1: cancelling, drivers and their leave, trips and proofs of delivery.
 */
class DataController extends ApiController
{
    /** Longest period of one GET /trips call. */
    private const MAX_DAYS = 92;

    /** Cancel a shipment or an expected receipt that has not left / not been started yet. */
    public function cancel(Request $request, OrderService $orders, PlanningService $planning): JsonResponse
    {
        $data = $request->validate([
            'external_id' => ['required', 'string', 'max:100'],
            'kind' => ['required', 'in:order,receipt'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        [$http, $body] = DB::transaction(fn () => $data['kind'] === 'order'
            ? $this->cancelOrder($data['external_id'], $data['note'] ?? null, $orders, $planning)
            : $this->cancelReceipt($data['external_id']));

        $this->log($request, "{$data['kind']}.cancel", $data['kind'], $data['external_id'], $http === 200 ? 'ok' : 'error', $http, $body['error']['message'] ?? null);

        return response()->json($body, $http);
    }

    /** Create or update drivers from the staff list. Only the drivers sent are touched. */
    public function drivers(Request $request, DriverAccountService $accounts): JsonResponse
    {
        $data = $request->validate([
            'drivers' => ['required', 'array', 'min:1', 'max:500'],
            'drivers.*.hr_id' => ['required', 'integer', 'min:1', 'distinct'],
            'drivers.*.code' => ['required', 'string', 'max:50'],
            'drivers.*.name' => ['required', 'string', 'max:255'],
            'drivers.*.phone' => ['nullable', 'string', 'max:32'],
            'drivers.*.active' => ['nullable', 'boolean'],
        ]);

        $failed = 0;
        $result = [];
        foreach ($data['drivers'] as $row) {
            try {
                $driver = DB::transaction(fn () => $this->saveDriver($row, $accounts));
                $result[] = ['hr_id' => (int) $row['hr_id'], 'driver_id' => $driver?->id, 'code' => $driver?->code];
            } catch (OverflowException|ValidationException $e) {
                $failed++;
                $result[] = ['hr_id' => (int) $row['hr_id'], 'driver_id' => null, 'code' => null, 'error' => $e->getMessage()];
            }
        }
        $this->log($request, 'driver.sync', 'driver', null, $failed ? 'error' : 'ok', 200, 'count='.count($result)." failed={$failed}");

        return response()->json(['data' => $result]);
    }

    /** Replace the leave days of one driver that came from Finax. */
    public function absences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'hr_id' => ['required', 'integer', 'min:1'],
            'days' => ['present', 'array', 'max:400'],
            'days.*.from' => ['required', 'date_format:Y-m-d'],
            'days.*.to' => ['required', 'date_format:Y-m-d', 'after_or_equal:days.*.from'],
            'days.*.label' => ['nullable', 'string', 'max:120'],
        ]);

        $driver = Driver::query()->fromSource(ApiClient::FINAX, "h:{$data['hr_id']}")->first();
        if ($driver === null) {
            return $this->error(404, 'driver_not_found', __('Sürücü tapılmadı. Əvvəlcə sürücünü göndərin.'));
        }

        DB::transaction(function () use ($driver, $data) {
            Driver::query()->whereKey($driver->id)->lockForUpdate()->first(); // two syncs at once must not add up
            $driver->absences()->where('source', ApiClient::FINAX)->delete();
            foreach ($data['days'] as $day) {
                $driver->absences()->create([
                    'source' => ApiClient::FINAX, 'date_from' => $day['from'], 'date_to' => $day['to'], 'label' => $day['label'] ?? null,
                ]);
            }
        });
        $this->log($request, 'driver.absences', 'driver', $driver->external_id, 'ok', 200, 'count='.count($data['days']));

        return response()->json(['data' => ['hr_id' => (int) $data['hr_id'], 'driver_id' => $driver->id, 'count' => count($data['days'])]]);
    }

    /** Today at a glance, for the Finax dashboard. */
    public function overview(): JsonResponse
    {
        $today = today()->toDateString();
        $running = Trip::query()->with(['driver', 'vehicle', 'stops'])->where('status', TripStatus::InProgress->value)->orderBy('number')->get();

        return response()->json(['data' => [
            'today' => [
                'trips' => Trip::query()->whereDate('planned_date', $today)->whereNotIn('status', [TripStatus::Draft->value, TripStatus::Cancelled->value])->count(),
                'active' => $running->count(),
                'delivered' => Order::query()->whereDate('delivered_at', $today)->count(),
                'failed' => Order::query()->whereHas('events', fn ($q) => $q->where('to_status', OrderStatus::Failed->value)->whereDate('created_at', $today))->count(),
                'late' => $running->filter(fn (Trip $t) => $t->isLate())->count(),
            ],
            // Collected in cash and still with the drivers.
            'cod_open' => round((float) Payment::query()->where('method', 'cash')->where('status', Payment::STATUS_COLLECTED)->sum('amount'), 2),
            'drivers_on_road' => $running->filter(fn (Trip $t) => $t->driver !== null)->map(fn (Trip $t) => [
                'code' => $t->driver->code,
                'name' => $t->driver->name,
                'plate' => $t->vehicle?->plate,
                'trip_no' => $t->number,
                'done' => $t->stops->filter(fn (TripStop $s) => $s->status->isDone())->count(),
                'total' => $t->stops->count(),
            ])->values(),
        ]]);
    }

    /** Dispatched trips of a period by planned date, in the same shape as the trip webhooks. */
    public function trips(Request $request, PlanningService $planning): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        if (Carbon::parse($data['from'])->diffInDays(Carbon::parse($data['to'])) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => __('Dövr ən çox :n gün ola bilər.', ['n' => self::MAX_DAYS])]);
        }

        $trips = Trip::query()->with(PlanningService::TRIP_PAYLOAD_RELATIONS)
            ->whereIn('status', [TripStatus::Ready->value, TripStatus::InProgress->value, TripStatus::Completed->value])
            ->whereDate('planned_date', '>=', $data['from'])->whereDate('planned_date', '<=', $data['to'])
            ->orderBy('planned_date')->orderBy('id')->get();

        return response()->json(['data' => $trips->map(fn (Trip $t) => $planning->tripPayload($t, true))]);
    }

    /** The bytes of a signature / photo, only if the delivery was for a Finax shipment. */
    public function pod(int $pod, string $kind, int $index = 0): StreamedResponse|JsonResponse
    {
        $proof = ProofOfDelivery::query()->find($pod);
        $allowed = $proof && Order::query()->where('source', ApiClient::FINAX)->whereIn('id', $proof->order_ids ?? [])->exists();
        $path = ! $allowed ? null : ($kind === 'signature' ? $proof->signature_path : ($proof->photo_paths[$index] ?? null));
        if ($path === null || ! Storage::disk('local')->exists($path)) {
            return $this->error(404, 'not_found', __('Fayl tapılmadı.'));
        }

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // ------------------------------------------------------------------

    /** @return array{0: int, 1: array<string, mixed>} */
    private function cancelOrder(string $externalId, ?string $note, OrderService $orders, PlanningService $planning): array
    {
        $order = Order::query()->fromSource(ApiClient::FINAX, $externalId)->lockForUpdate()->first();
        if ($order === null) {
            return $this->notFound();
        }

        $onRoad = $order->trip?->status === TripStatus::InProgress;
        if ($order->status !== OrderStatus::Cancelled) {
            if ($onRoad || ! in_array($order->status, [OrderStatus::New, OrderStatus::Planned, OrderStatus::Picking, OrderStatus::Picked, OrderStatus::Loaded, OrderStatus::Failed], true)) {
                return $this->inProgress(__('Sifariş ":n" artıq ":s" statusundadır, ləğv etmək olmaz.', ['n' => $order->number, 's' => $order->status->getLabel()]));
            }
            $context = ['channel' => 'api', 'note' => $note];
            if (! in_array($order->status, [OrderStatus::New, OrderStatus::Failed], true)) {
                // Off the trip first (frees the stop, the load and the picked stock), then cancelled.
                try {
                    $order->trip ? $planning->removeOrder($order, $note) : $orders->transition($order, OrderStatus::New, $context);
                } catch (PlanningException $e) {
                    return $this->inProgress($e->getMessage());
                }
            }
            $orders->transition($order, OrderStatus::Cancelled, $context);
        }

        return [200, ['data' => ['kind' => 'order', 'external_id' => $externalId, 'status' => OrderStatus::Cancelled->value]]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function cancelReceipt(string $externalId): array
    {
        $receipt = Receipt::query()->fromSource(ApiClient::FINAX, $externalId)->lockForUpdate()->first();
        if ($receipt === null) {
            return $this->notFound();
        }
        if ($receipt->status === 'expected') {
            $receipt->forceFill(['status' => 'cancelled'])->save();
        }
        if ($receipt->status !== 'cancelled') {
            return $this->inProgress(__('Qəbul ":n" artıq başlayıb, ləğv etmək olmaz.', ['n' => $receipt->number]));
        }

        return [200, ['data' => ['kind' => 'receipt', 'external_id' => $externalId, 'status' => 'cancelled']]];
    }

    private function saveDriver(array $row, DriverAccountService $accounts): ?Driver
    {
        $externalId = "h:{$row['hr_id']}";
        $active = (bool) ($row['active'] ?? true);
        $driver = Driver::query()->withTrashed()->fromSource(ApiClient::FINAX, $externalId)->first();

        if ($driver === null) {
            // The code may already be taken by a driver entered by hand: then it is the same person.
            $driver = Driver::query()->withTrashed()->where('code', $row['code'])->first();
            if ($driver?->source === ApiClient::FINAX && $driver->external_id !== null) {
                throw ValidationException::withMessages(['code' => __('":c" kodu başqa sürücüyə məxsusdur.', ['c' => $row['code']])]);
            }
            if ($driver === null && ! $active) {
                return null; // left before ever being sent
            }
            $driver ??= new Driver(['code' => $row['code'], 'is_active' => false]);
        }

        $working = $driver->exists && $driver->is_active && ! $driver->trashed();
        if ($active && ! $working) {
            $accounts->assertDriverLimit();
        }

        $driver->fill(['source' => ApiClient::FINAX, 'external_id' => $externalId, 'name' => $row['name'], 'is_active' => $active]);
        if (filled($row['phone'] ?? null)) {
            $driver->phone = $row['phone'];
        }
        if ($active) {
            $driver->deleted_at = null;
        }
        $driver->save();

        return $driver;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function notFound(): array
    {
        return [404, ['error' => ['code' => 'not_found', 'message' => __('Sənəd tapılmadı.')]]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function inProgress(string $message): array
    {
        return [409, ['error' => ['code' => 'in_progress', 'message' => $message]]];
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
