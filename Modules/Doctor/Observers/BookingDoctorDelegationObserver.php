<?php

namespace Modules\Doctor\Observers;

use Modules\Booking\Observers\BookingAccountingObserver;
use Modules\Doctor\Models\BookingDoctorDelegation;

/**
 * A delegated / anesthesia fee comes out of the primary doctor's share:
 * adding, changing or removing one re-posts the booking's dues.
 */
class BookingDoctorDelegationObserver
{
    public function saved(BookingDoctorDelegation $delegation): void
    {
        if ($delegation->wasRecentlyCreated || $delegation->wasChanged(['amount', 'status', 'doctor_id'])) {
            BookingAccountingObserver::scheduleResync($delegation->booking_id);
        }
    }

    public function deleted(BookingDoctorDelegation $delegation): void
    {
        BookingAccountingObserver::scheduleResync($delegation->booking_id);
    }
}
