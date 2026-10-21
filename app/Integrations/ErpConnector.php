<?php

namespace App\Integrations;

use App\Models\Order;
use Generator;

/**
 * A connector translates one ERP's data into the canonical payloads accepted
 * by MasterDataService / OrderService (the same shape as the REST API), and
 * reports delivery results back.
 */
interface ErpConnector
{
    /** Throws with a readable message when the ERP cannot be reached. */
    public function test(): string;

    /** @return Generator<int, array> customer payloads (PayloadRules::customer) */
    public function customers(?string $since): Generator;

    /** @return Generator<int, array> item payloads (PayloadRules::item) */
    public function items(?string $since): Generator;

    /** @return Generator<int, array> order payloads (PayloadRules::order) */
    public function orders(?string $since): Generator;

    /** Write the delivery outcome of an order back to the ERP; false when unsupported. */
    public function pushOrderResult(Order $order): bool;
}
