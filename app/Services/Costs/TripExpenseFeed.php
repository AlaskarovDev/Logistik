<?php

namespace App\Services\Costs;

use App\Enums\TripStatus;
use App\Models\FuelLog;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;

/**
 * Money really spent on a trip, for the accounting system: extra expenses,
 * fuel bought during the trip and the driver's pay (the same figure as in
 * TripEconomics, fixed when the trip is closed). "rid" identifies a record.
 */
class TripExpenseFeed
{
    public function __construct(
        private WebhookDispatcher $webhooks,
        private CurrentTenant $current,
        private TripEconomics $economics,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function for(Trip $trip): array
    {
        $trip->loadMissing(['expenses', 'fuelLogs']);

        return [
            ...$trip->expenses->sortBy('id')->map(fn (TripExpense $e) => $this->expense($e, $trip))->values()->all(),
            ...$trip->fuelLogs->filter(fn (FuelLog $f) => $f->amount > 0)->sortBy('id')->map(fn (FuelLog $f) => $this->fuel($f, $trip))->values()->all(),
            ...array_filter([$this->pay($trip)]),
        ];
    }

    public function expenseSaved(TripExpense $expense): void
    {
        $this->announce($expense->trip_id, fn (Trip $trip) => $this->expense($expense, $trip));
    }

    public function expenseDeleted(TripExpense $expense): void
    {
        $this->announce($expense->trip_id, fn (Trip $trip) => ['deleted' => true] + $this->expense($expense, $trip));
    }

    public function fuelSaved(FuelLog $log): void
    {
        $this->announce($log->trip_id, fn (Trip $trip) => $this->fuel($log, $trip));
    }

    /** The fuel no longer belongs to the trip: deleted, moved to no trip or without an amount. */
    public function fuelRemoved(FuelLog $log, int $tripId, float $amount): void
    {
        $this->announce($tripId, fn (Trip $trip) => ['deleted' => true, 'amount' => round($amount, 2)] + $this->fuel($log, $trip));
    }

    public function payFixed(Trip $trip): void
    {
        if ($pay = $this->pay($trip)) {
            $this->webhooks->dispatch('trip.expense', $pay);
        }
    }

    /** @param  \Closure(Trip): array<string, mixed>  $payload */
    private function announce(?int $tripId, \Closure $payload): void
    {
        $trip = $tripId ? Trip::query()->find($tripId) : null;
        if ($trip !== null) {
            $this->webhooks->dispatch('trip.expense', $payload($trip));
        }
    }

    private function expense(TripExpense $expense, Trip $trip): array
    {
        return $this->entry("exp:{$expense->id}", $trip, $expense->type, __(TripExpense::TYPES[$expense->type] ?? $expense->type),
            (float) $expense->amount, $expense->created_at, $expense->note);
    }

    private function fuel(FuelLog $log, Trip $trip): array
    {
        $payment = ['cash' => __('Nağd'), 'card' => __('Kart'), 'fuel_card' => __('Yanacaq kartı')][$log->payment_method] ?? null;

        return $this->entry("fuel:{$log->id}", $trip, 'fuel', __('Yanacaq'), (float) $log->amount, $log->filled_at,
            implode(' · ', array_filter([round($log->liters, 2).' l', $log->station, $payment, $log->note])));
    }

    private function pay(Trip $trip): ?array
    {
        if ($trip->status !== TripStatus::Completed) {
            return null; // only an estimate until the trip is closed
        }
        $amount = (float) ($trip->economics['driver'] ?? $this->economics->for($trip)['driver']);

        return $amount > 0
            ? $this->entry("pay:{$trip->id}", $trip, 'driver_pay', __('Sürücünün reys haqqı'), $amount, $trip->completed_at, $trip->driver?->name)
            : null;
    }

    private function entry(string $rid, Trip $trip, string $type, string $label, float $amount, ?Carbon $date, ?string $note): array
    {
        return [
            'rid' => $rid,
            'trip_id' => $trip->id,
            'trip_number' => $trip->number,
            'type' => $type,
            'label' => $label,
            'amount' => round($amount, 2),
            'currency' => $this->current->getOrFail()->currency ?: 'AZN',
            'date' => ($date ?? $trip->planned_date)->toDateString(),
            'note' => $note,
            'deleted' => false,
            'at_ms' => now()->getTimestampMs(), // when this state was read: a retried older event is recognised by it
        ];
    }
}
