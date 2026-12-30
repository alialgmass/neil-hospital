<?php

namespace Modules\MedicalRecord\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only custody row of the physical medical file (NIC-MR-FM-27).
 */
class TrackingEntry extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'medical_record_tracking';

    protected $fillable = [
        'episode_id',
        'moved_at',
        'from_location',
        'to_location',
        'delivered_by_name',
        'received_by_name',
        'page_count',
        'notes',
        'created_by',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'moved_at' => 'datetime',
            'page_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('File tracking rows are append-only.'));
        static::deleting(fn () => throw new LogicException('File tracking rows are append-only.'));
    }

    public function episode(): BelongsTo
    {
        return $this->belongsTo(Episode::class);
    }
}
