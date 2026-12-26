<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseInvoiceItem extends Model
{
    protected $table = 'purchase_invoice_items';

    protected $fillable = ['invoice_id', 'item_id', 'item_name', 'power', 'cylinder', 'axis', 'lot_no', 'qty', 'unit_cost', 'sell_price', 'expiry_date', 'total'];

    protected $casts = [
        'expiry_date' => 'date:Y-m-d',
        'power' => 'decimal:2',
        'cylinder' => 'decimal:2',
        'qty' => 'decimal:2',
        'unit_cost' => 'decimal:2',
        'sell_price' => 'decimal:2',
        'total' => 'decimal:2',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class, 'invoice_id');
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id');
    }
}
