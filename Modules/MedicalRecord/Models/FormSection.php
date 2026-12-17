<?php

namespace Modules\MedicalRecord\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Enums\SectionStatus;

/**
 * One independently signed part of a form instance.
 *
 * submitted_at / signed_at are the real server times of the user's actions;
 * workflow_timestamp is the calculated 15-minute sequence time and must never
 * be presented as when care happened.
 */
class FormSection extends Model
{
    use HasUlids;

    protected $table = 'medical_form_sections';

    protected $fillable = [
        'form_instance_id',
        'section_key',
        'status',
        'data',
        'data_version',
        'submitted_at',
        'submitted_by',
        'signed_at',
        'signed_by',
        'workflow_timestamp',
        'available_at',
        'out_of_sequence',
    ];

    protected function casts(): array
    {
        return [
            'status' => SectionStatus::class,
            'data' => 'array',
            'data_version' => 'integer',
            'submitted_at' => 'datetime',
            'signed_at' => 'datetime',
            'workflow_timestamp' => 'datetime',
            'available_at' => 'datetime',
            'out_of_sequence' => 'boolean',
        ];
    }

    public function definition(): SectionDefinition
    {
        return $this->formInstance->definition()->section($this->section_key)
            ?? abort(404, 'قسم غير معروف في النموذج.');
    }

    public function formInstance(): BelongsTo
    {
        return $this->belongsTo(FormInstance::class);
    }

    public function signatures(): HasMany
    {
        return $this->hasMany(Signature::class, 'section_id');
    }

    public function signedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    public function isSigned(): bool
    {
        return $this->status !== SectionStatus::Draft;
    }
}
