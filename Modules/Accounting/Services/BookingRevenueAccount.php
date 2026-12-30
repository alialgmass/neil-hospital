<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Facades\Log;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\AccountGroup;
use Modules\Accounting\Exceptions\AccountingException;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;

/**
 * The revenue account a booking's collection is credited to — shared by every
 * posting that books or carves out of that revenue, so they always land on
 * the same account.
 */
class BookingRevenueAccount
{
    public function __construct(private readonly AccountResolver $accountResolver) {}

    /**
     * The service's own revenue account when it is a valid, active, postable
     * revenue account; otherwise the department's guide account (the
     * misconfiguration is logged instead of posting to a bad account).
     */
    public function idFor(Booking $booking): string
    {
        if ($booking->service_id) {
            $serviceAccountId = $booking->service?->revenue_account_id
                ?? Service::whereKey($booking->service_id)->value('revenue_account_id');

            if ($serviceAccountId) {
                try {
                    $account = $this->accountResolver->mustBePostableAndActive($serviceAccountId);

                    if ($account->group !== AccountGroup::Revenues) {
                        throw new AccountingException("Service revenue_account_id {$account->code} is not a revenue account.");
                    }

                    return $account->id;
                } catch (AccountingException $e) {
                    Log::warning('Invalid service.revenue_account_id override — falling back to dept revenue account.', [
                        'service_id' => $booking->service_id,
                        'booking_file_no' => $booking->file_no,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $this->accountResolver->id(AccountCode::deptRevenueCode($booking->dept));
    }
}
