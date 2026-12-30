<?php

namespace Modules\MedicalRecord\Models;

use App\Enums\Department;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Booking\Models\Booking;
use Modules\MedicalRecord\Enums\EpisodeStatus;

/**
 * One admission's medical file. Identity stays on the booking; the episode only
 * groups the forms of that admission.
 */
class Episode extends Model
{
    use HasUlids;

    protected $table = 'medical_record_episodes';

    protected $fillable = [
        'booking_id',
        'file_no',
        'dept',
        'admitted_at',
        'discharged_at',
        'status',
        'close_reason',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'dept' => Department::class,
            'status' => EpisodeStatus::class,
            'admitted_at' => 'datetime',
            'discharged_at' => 'datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function formInstances(): HasMany
    {
        return $this->hasMany(FormInstance::class);
    }

    public function trackingEntries(): HasMany
    {
        return $this->hasMany(TrackingEntry::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isOpen(): bool
    {
        return $this->status === EpisodeStatus::Open;
    }

    public function acceptsChanges(): bool
    {
        return in_array($this->status, [EpisodeStatus::Open, EpisodeStatus::Discharged], true);
    }
}
