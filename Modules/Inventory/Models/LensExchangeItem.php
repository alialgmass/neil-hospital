<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Inventory\Enums\ExchangeDirection;

class LensExchangeItem extends Model
{
    protected $fillable = ['exchange_id', 'item_id', 'direction', 'item_name', 'qty', 'unit_cost'];

    protected $casts = [
        'direction' => ExchangeDirection::class,
        'qty' => 'decimal:2',
        'unit_cost' => 'decimal:2',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id');
    }
}
