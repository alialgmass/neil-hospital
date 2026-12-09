<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Inventory\Enums\ItemUnit;

/**
 * A catalog entry (lens model / medicine / supply). Physical stock lives in
 * `inventory` rows — one per product + lens power + lot.
 */
class InventoryProduct extends Model
{
    use HasUlids;

    protected $fillable = [
        'category_id', 'company_id', 'lens_type_id', 'code', 'name', 'generic_name', 'unit',
        'min_quantity', 'a_constant', 'is_toric', 'default_cost', 'default_price', 'is_active',
    ];

    protected $casts = [
        'unit' => ItemUnit::class,
        'min_quantity' => 'decimal:2',
        'a_constant' => 'decimal:2',
        'default_cost' => 'decimal:2',
        'default_price' => 'decimal:2',
        'is_toric' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(InventoryCategory::class, 'category_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(InventoryCompany::class, 'company_id');
    }

    public function lensType(): BelongsTo
    {
        return $this->belongsTo(LensType::class, 'lens_type_id');
    }

    public function suppliers(): BelongsToMany
    {
        return $this->belongsToMany(Supplier::class, 'inventory_product_supplier', 'product_id', 'supplier_id');
    }

    public function stockLines(): HasMany
    {
        return $this->hasMany(InventoryItem::class, 'product_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function hasPowers(): bool
    {
        return (bool) $this->category?->has_powers;
    }

    /** "model — lens type" for lenses, the plain name otherwise. */
    public function displayName(): string
    {
        return $this->lensType ? "{$this->name} — {$this->lensType->name}" : $this->name;
    }
}
