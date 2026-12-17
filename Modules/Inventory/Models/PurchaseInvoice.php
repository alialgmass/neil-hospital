<?php

namespace Modules\Inventory\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Inventory\Enums\InvoiceStatus;
use Modules\Inventory\Enums\PurchasePayMethod;

class PurchaseInvoice extends Model
{
    use HasUlids;

    protected $fillable = [
        'invoice_no', 'supplier_invoice_no', 'pay_method', 'supplier_id', 'invoice_date', 'subtotal', 'discount',
        'total', 'paid_amount', 'remaining', 'status', 'notes', 'created_by',
    ];

    protected $casts = [
        'invoice_date' => 'date',
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'total' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'remaining' => 'decimal:2',
        'status' => InvoiceStatus::class,
        'pay_method' => PurchasePayMethod::class,
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseInvoiceItem::class, 'invoice_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
