<?php

namespace Modules\Inventory\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LensExchange extends Model
{
    use HasUlids;

    protected $fillable = ['exchange_no', 'supplier_id', 'exchange_date', 'out_value', 'in_value', 'notes', 'created_by'];

    protected $casts = [
        'exchange_date' => 'date:Y-m-d',
        'out_value' => 'decimal:2',
        'in_value' => 'decimal:2',
    ];

    /** The hospital we swap lenses with — a supplier of type LensExchangeParty. */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(LensExchangeItem::class, 'exchange_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
