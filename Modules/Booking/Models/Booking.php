<?php

namespace Modules\Booking\Models;

use App\Enums\Department;
use App\Enums\EyeSide;
use App\Enums\KinshipDegree;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Observers\BookingAccountingObserver;
use Modules\Booking\States\BookingStatus;
use Modules\Booking\States\CancelledState;
use Modules\Booking\States\CompletedElectronicState;
use Modules\Booking\States\CompletedState;
use Modules\Clinic\Models\ClinicSheet;
use Modules\Clinic\Models\MedicalExamination;
use Modules\Doctor\Models\BookingDoctorDelegation;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorEntitlement;
use Modules\Insurance\Enums\InsuranceDecision;
use Modules\Insurance\Models\InsuranceClaim;
use Modules\Labs\Models\DiagnosticResult;
use Modules\Surgery\Models\Surgery;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\ModelStates\HasStates;

#[ObservedBy(BookingAccountingObserver::class)]
class Booking extends Model implements HasMedia
{
    use HasStates;
    use HasUlids;
    use InteractsWithMedia;

    protected $fillable = [
        'file_no',
        'patient_name',
        'patient_phone',
        'patient_address',
        'patient_age',
        'national_id',
        'gender',
        'kinship_degree',
        'dept',
        'service_name',
        'service_id',
        'doctor_id',
        'ins_company_id',
        'insurance_decision',
        'visit_date',
        'visit_time',
        'price',
        'discount',
        'ins_amount',
        'paid_amount',
        'pay_method',
        'pay_status',
        'status',
        'cancel_reason',
        'visit_note',
        'bed_no',
        'eye_side',
        'analysis_type',
        'analysis_notes',
        'created_by',
    ];

    protected $casts = [
        'visit_date' => 'date',
        'price' => 'decimal:2',
        'discount' => 'decimal:2',
        'ins_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'patient_age' => 'integer',
        'dept' => Department::class,
        'pay_method' => PayMethod::class,
        'pay_status' => PayStatus::class,
        'status' => BookingStatus::class,
        'eye_side' => EyeSide::class,
        'kinship_degree' => KinshipDegree::class,
        'insurance_decision' => InsuranceDecision::class,
    ];

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * Multiple selected services for departments that allow more than one
     * service per booking (currently: Labs). Single-service departments
     * keep using service_id/service_name on the booking row itself.
     */
    public function services(): HasMany
    {
        return $this->hasMany(BookingService::class);
    }

    public function insuranceCompany(): BelongsTo
    {
        return $this->belongsTo(InsuranceCompany::class, 'ins_company_id');
    }

    public function insuranceClaim(): HasOne
    {
        return $this->hasOne(InsuranceClaim::class, 'booking_id');
    }

    public function doctorEntitlement(): HasOne
    {
        return $this->hasOne(DoctorEntitlement::class, 'booking_id');
    }

    public function doctorDelegations(): HasMany
    {
        return $this->hasMany(BookingDoctorDelegation::class, 'booking_id');
    }

    public function clinicSheet(): HasOne
    {
        return $this->hasOne(ClinicSheet::class);
    }

    public function medicalExamination(): HasOne
    {
        return $this->hasOne(MedicalExamination::class);
    }

    public function diagnosticResults(): HasMany
    {
        return $this->hasMany(DiagnosticResult::class);
    }

    public function surgery(): HasOne
    {
        return $this->hasOne(Surgery::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('archive-files');
    }

    public function getNetAmountAttribute(): float
    {
        return max(0, (float) $this->price - (float) $this->discount - (float) $this->ins_amount);
    }

    public function getRemainingAmountAttribute(): float
    {
        return max(0, $this->getNetAmountAttribute() - (float) $this->paid_amount);
    }

    public function isInsurance(): bool
    {
        return $this->pay_method === PayMethod::Insurance;
    }

    public function isCompleted(): bool
    {
        return $this->status instanceof CompletedState
            || $this->status instanceof CompletedElectronicState;
    }

    /**
     * The patient owes money and nothing was recorded on the pay screen yet.
     * Insurance / contract bookings follow their own cycle.
     */
    public function isAwaitingPayment(): bool
    {
        return $this->pay_status === PayStatus::Unpaid
            && ! $this->pay_method->isThirdParty()
            && blank($this->ins_company_id)
            && round((float) $this->net_amount, 2) > 0;
    }

    /** An insurance / contract fee is earned when the case is done, not when it is booked. */
    public function canAccrueDoctorDues(): bool
    {
        return ! $this->pay_method->isThirdParty() || $this->isCompleted();
    }

    /**
     * Delegated / anesthesia doctors have earned their flat fee: something was
     * collected on the case, or it was closed out with nothing collected (their
     * fee is then the primary doctor's debt).
     */
    public function accruesDelegatedDues(): bool
    {
        if ($this->status instanceof CancelledState) {
            return false;
        }

        if ($this->pay_method->isThirdParty()) {
            return $this->isCompleted();
        }

        return (float) $this->paid_amount > 0 || $this->pay_status === PayStatus::Paid;
    }

    /**
     * A surgery's doctor share is the paid amount net of its supplies, and
     * supplies are recorded on the surgery after the patient pays. Accruing
     * at payment time posted the gross share and later reversed it once the
     * supplies arrived; instead the primary doctor's share is accrued once,
     * already net, when the surgery is completed.
     */
    public function defersDoctorDuesUntilCompletion(): bool
    {
        return $this->dept === Department::Surgery && ! $this->isCompleted();
    }
}
