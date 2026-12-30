<?php

namespace Modules\Booking\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Modules\Accounting\Actions\AutoPostDevelopmentFeeAction;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\AlignmentLog;
use Modules\Accounting\Services\BookingRevenueAccount;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Booking\States\CancelledState;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;

/**
 * A service was edited: everything its bookings posted from the service's
 * settings follows the edit.
 *
 * - doctor-share inputs (price, center split, eye prices, default doctor fee,
 *   development-fund fee) → each case's doctor dues / pending entitlement;
 * - development-fund fee → each case's fund transfer and revenue share;
 * - revenue account → the case's revenue lines move to the new account.
 *
 * Cancelled bookings and settled doctor entitlements are never touched.
 */
class ResyncServiceAccountingAction
{
    /** Service fields the doctor's share of a case is computed from. */
    public const DOCTOR_SHARE_FIELDS = [
        'price', 'one_eye_price', 'both_eyes_price', 'center_type', 'center_val',
        'default_dr_fee', 'dev_treasury_fee',
    ];

    /** Journal sources a booking's revenue lines are posted under. */
    private const REVENUE_SOURCES = [JournalSource::BOOKING, JournalSource::AUTO_BOOKING, JournalSource::REVERSAL];

    public function __construct(
        private readonly SyncBookingDoctorDuesAction $syncBookingDoctorDues,
        private readonly AutoPostDevelopmentFeeAction $autoPostDevelopmentFee,
        private readonly BookingRevenueAccount $bookingRevenueAccount,
        private readonly AlignmentLog $alignmentLog,
        private readonly AccountResolver $accountResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $original  The service's attributes before the edit.
     * @param  list<string>  $changed  The attributes the edit changed.
     */
    public function execute(string $serviceId, array $original, array $changed): void
    {
        DB::transaction(function () use ($serviceId, $original, $changed): void {
            if (in_array('revenue_account_id', $changed, true)) {
                $this->moveRevenueLines($serviceId, $original['revenue_account_id'] ?? null);
            }

            if (in_array('dev_treasury_fee', $changed, true)) {
                $this->bookingsOf($serviceId)->each(fn (Booking $booking) => $this->autoPostDevelopmentFee->resync($booking));
            }

            if (array_intersect(self::DOCTOR_SHARE_FIELDS, $changed) !== []) {
                $this->syncBookingDoctorDues->resyncForService($serviceId);
            }
        });
    }

    /** Re-point the service's bookings' revenue lines from the old revenue account to the new one. */
    private function moveRevenueLines(string $serviceId, ?string $oldServiceAccountId): void
    {
        $moved = false;

        $this->bookingsOf($serviceId)->each(function (Booking $booking) use ($oldServiceAccountId, &$moved): void {
            $newId = $this->bookingRevenueAccount->idFor($booking);
            $oldId = $this->revenueAccountIdWith($booking, $oldServiceAccountId);

            if ($oldId === $newId) {
                return;
            }

            foreach (['credit_account_id', 'debit_account_id'] as $column) {
                $count = JournalEntry::where('reference', $booking->file_no)
                    ->whereIn('source', array_map(fn (JournalSource $source) => $source->value, self::REVENUE_SOURCES))
                    ->where($column, $oldId)
                    ->update([$column => $newId]);

                $moved = $moved || $count > 0;
            }
        });

        if ($moved) {
            $this->alignmentLog->recomputeBalances();
        }
    }

    /** The revenue account the booking resolved to while the service pointed at $serviceAccountId. */
    private function revenueAccountIdWith(Booking $booking, ?string $serviceAccountId): string
    {
        // No override: the department's guide account (idFor() would read the
        // service's new value from the database instead).
        if ($serviceAccountId === null) {
            return $this->accountResolver->id(AccountCode::deptRevenueCode($booking->dept));
        }

        $probe = (clone $booking)->setRelation(
            'service',
            (new Service)->forceFill(['id' => $booking->service_id, 'revenue_account_id' => $serviceAccountId]),
        );

        return $this->bookingRevenueAccount->idFor($probe);
    }

    /** @return LazyCollection<int, Booking> */
    private function bookingsOf(string $serviceId)
    {
        return Booking::where('service_id', $serviceId)
            ->where('status', '!=', CancelledState::$name)
            ->lazyById(200);
    }
}
