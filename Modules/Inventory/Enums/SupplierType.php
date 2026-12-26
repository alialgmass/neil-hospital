<?php

namespace Modules\Inventory\Enums;

/**
 * Supplier `type` is free text for ordinary suppliers; this enum names the
 * one value the system itself relies on — hospitals we swap lenses with,
 * which post to a supplier sub-ledger like any other supplier.
 */
enum SupplierType: string
{
    case LensExchangeParty = 'جهة تبادل عدسات';
}
