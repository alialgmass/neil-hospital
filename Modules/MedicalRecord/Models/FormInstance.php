<?php

namespace Modules\MedicalRecord\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Booking\Models\Booking;
use Modules\MedicalRecord\Catalog\FormCatalog;
use Modules\MedicalRecord\Catalog\FormDefinition;
use Modules\MedicalRecord\Enums\FormInstanceStatus;

/**
 * One filled copy of a catalog form. Unique forms always use sequence 1, so the
 * (episode, form, sequence) unique index makes duplicates impossible.
 */
class FormInstance extends Model
{
    use HasUlids;

    protected $table = 'medical_form_instances';

    protected $fillable = [
        'episode_id',
        'booking_id',
        'form_code',
        'form_revision',
        'sequence_no',
        'status',
        'source_type',
        'source_id',
        'completed_by',
        'completed_at',
        'cancel_reason',
        'cancelled_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => FormInstanceStatus::class,
            'sequence_no' => 'integer',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function definition(): FormDefinition
    {
        return FormCatalog::findOrFail($this->form_code);
    }

    public function episode(): BelongsTo
    {
        return $this->belongsTo(Episode::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function sections(): HasMany
    {
        return $this->hasMany(FormSection::class);
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function isCancelled(): bool
    {
        return $this->status === FormInstanceStatus::Cancelled;
    }
}
