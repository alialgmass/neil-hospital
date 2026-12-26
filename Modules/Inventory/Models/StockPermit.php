<?php

namespace Modules\Inventory\Models;

use App\Enums\Department;
use App\Enums\EyeSide;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Inventory\Enums\PermitType;
use Modules\Inventory\Enums\StockPermitSource;

class StockPermit extends Model
{
    use HasUlids;

    protected $fillable = [
        'permit_no',
        'type',
        'source',
        'supplier_id',
        'department',
        'reason',
        'patient_name',
        'file_no',
        'eye',
        'doctor_id',
        'insurance_company_id',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'type' => PermitType::class,
        'source' => StockPermitSource::class,
        'department' => Department::class,
        'eye' => EyeSide::class,
    ];

    public function items(): HasMany
    {
        return $this->hasMany(StockPermitItem::class, 'permit_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
