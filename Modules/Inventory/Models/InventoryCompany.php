<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryCompany extends Model
{
    use HasUlids;

    /** Placeholder company for products with no known manufacturer. */
    public const GENERIC_CODE = 'GEN';

    protected $fillable = ['code', 'name'];

    public function products(): HasMany
    {
        return $this->hasMany(InventoryProduct::class, 'company_id');
    }
}
