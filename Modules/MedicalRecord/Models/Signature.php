<?php

namespace Modules\MedicalRecord\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\MedicalRecord\Enums\SignatureAction;

/**
 * Immutable signature / audit row. Never updated or deleted: corrections are new
 * "amend" rows that keep the previous snapshot.
 */
class Signature extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'medical_record_signatures';

    protected $fillable = [
        'section_id',
        'action',
        'user_id',
        'user_name',
        'role_names',
        'responsibility',
        'signed_at',
        'data_version',
        'data_snapshot',
        'reason',
        'out_of_sequence',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'action' => SignatureAction::class,
            'signed_at' => 'datetime',
            'data_version' => 'integer',
            'data_snapshot' => 'array',
            'out_of_sequence' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Medical record signatures are immutable.'));
        static::deleting(fn () => throw new LogicException('Medical record signatures are immutable.'));
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(FormSection::class, 'section_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
