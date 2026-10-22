<?php

namespace App\Integrations;

/** Optional connector capability: look up dispatch documents (irsaliyə) created for orders. */
interface ProvidesWaybills
{
    /**
     * @param  list<string>  $externalIds  ERP ids of the orders
     * @return array<string, string> order external id => waybill number
     */
    public function waybills(array $externalIds): array;
}
