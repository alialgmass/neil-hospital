<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Inventory\Enums\ItemCategory;

class InventoryCategory extends Model
{
    use HasUlids;

    protected $fillable = ['name', 'icon', 'has_powers', 'item_category', 'sort_order', 'is_active'];

    protected $casts = [
        'has_powers' => 'boolean',
        'is_active' => 'boolean',
        'item_category' => ItemCategory::class,
    ];

    public function products(): HasMany
    {
        return $this->hasMany(InventoryProduct::class, 'category_id');
    }
}
