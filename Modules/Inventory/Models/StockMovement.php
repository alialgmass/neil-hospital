<?php

namespace Modules\Inventory\Models;

use App\Enums\Department;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Modules\Inventory\Enums\StockMovementType;

class StockMovement extends Model
{
    use HasUlids;

    protected $fillable = [
        'item_id', 'item_name', 'type', 'qty', 'unit_cost', 'voucher_no', 'reference_type', 'reference_id',
        'department', 'patient_name', 'file_no', 'note', 'created_by', 'moved_at',
    ];

    protected $casts = [
        'type' => StockMovementType::class,
        'department' => Department::class,
        'qty' => 'decimal:2',
        'unit_cost' => 'decimal:2',
        'moved_at' => 'date:Y-m-d',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id');
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
