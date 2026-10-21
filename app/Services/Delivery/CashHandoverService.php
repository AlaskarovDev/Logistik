<?php

namespace App\Services\Delivery;

use App\Models\CashHandover;
use App\Models\Driver;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;

class CashHandoverService
{
    /** Cash the driver holds: collected cash payments not handed over yet. */
    public function outstanding(Driver $driver): float
    {
        return round((float) Payment::query()->where('driver_id', $driver->id)
            ->where('method', 'cash')->where('status', Payment::STATUS_COLLECTED)->sum('amount'), 2);
    }

    public function handover(Driver $driver, float $received, ?string $note, ?int $userId): CashHandover
    {
        return DB::transaction(function () use ($driver, $received, $note, $userId) {
            $payments = Payment::query()->where('driver_id', $driver->id)
                ->where('method', 'cash')->where('status', Payment::STATUS_COLLECTED)
                ->lockForUpdate()->get();

            if ($payments->isEmpty()) {
                throw new DeliveryException(__('Sürücüdə təhvil veriləcək nağd ödəniş yoxdur.'), 'nothing_to_hand_over');
            }

            $handover = CashHandover::query()->create([
                'driver_id' => $driver->id,
                'expected_amount' => round($payments->sum(fn ($p) => (float) $p->amount), 2),
                'received_amount' => round($received, 2),
                'received_by' => $userId,
                'note' => $note,
            ]);

            Payment::query()->whereIn('id', $payments->pluck('id'))->update([
                'status' => Payment::STATUS_HANDED_OVER,
                'cash_handover_id' => $handover->id,
            ]);

            activity('cash')->performedOn($handover)->event('cash_handover')
                ->withProperties(['expected' => (float) $handover->expected_amount, 'received' => (float) $handover->received_amount])
                ->log('cash_handover');

            return $handover;
        });
    }
}
