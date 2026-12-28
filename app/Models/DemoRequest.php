<?php

namespace App\Models;

use App\Enums\DemoRequestIntent;
use App\Enums\OrganizationType;
use Illuminate\Database\Eloquent\Model;

/** A lead submitted from the public HMS marketing page. */
class DemoRequest extends Model
{
    protected $fillable = [
        'intent',
        'full_name',
        'organization_name',
        'organization_type',
        'job_title',
        'phone',
        'email',
        'message',
        'locale',
    ];

    protected $casts = [
        'intent' => DemoRequestIntent::class,
        'organization_type' => OrganizationType::class,
    ];
}
