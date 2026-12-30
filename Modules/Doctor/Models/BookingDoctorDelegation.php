<?php

namespace Modules\Doctor\Models;

use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Enums\DelegationRole;
use Modules\Doctor\Enums\DelegationStatus;
use Modules\Doctor\Observers\BookingDoctorDelegationObserver;

#[ObservedBy(BookingDoctorDelegationObserver::class)]
class BookingDoctorDelegation extends Model
{
    use HasUlids;

    protected $fillable = [
        'booking_id',
        'doctor_id',
        'role',
        'service_id',
        'service_name',
        'amount',
        'status',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'role' => DelegationRole::class,
        'status' => DelegationStatus::class,
    ];

    /**
     * The fee's live accrual on the delegated doctor's account, posted by
     * either the cash or the insurance / contract path.
     *
     * @return Builder<JournalEntry>
     */
    public function liveAccruals(): Builder
    {
        return JournalEntry::query()
            ->where(fn (Builder $query) => $query
                ->where('idempotency_key', 'like', "doctor_dues:delegate:{$this->id}:%")
                ->orWhere('idempotency_key', 'like', "doctor_delegation_entitlement:%:{$this->id}%"))
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
