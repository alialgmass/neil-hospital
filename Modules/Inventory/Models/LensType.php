<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LensType extends Model
{
    use HasUlids;

    protected $fillable = ['name', 'code'];

    public function products(): HasMany
    {
        return $this->hasMany(InventoryProduct::class, 'lens_type_id');
    }
}
