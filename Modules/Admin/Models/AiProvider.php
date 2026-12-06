<?php

namespace Modules\Admin\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class AiProvider extends Model
{
    use HasUlids;

    protected $fillable = [
        'name',
        'driver',
        'model',
        'api_key',
        'base_url',
        'is_active',
    ];

    protected $casts = [
        'api_key' => 'encrypted',
        'is_active' => 'boolean',
    ];

    protected $hidden = [
        'api_key',
    ];

    /**
     * A safe hint for the UI: the last four characters of the stored key.
     */
    public function maskedApiKey(): ?string
    {
        $key = $this->api_key;

        if (blank($key)) {
            return null;
        }

        return '••••'.substr($key, -4);
    }
}
