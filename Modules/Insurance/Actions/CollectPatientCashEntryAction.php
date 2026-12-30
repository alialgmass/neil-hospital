<?php

namespace Modules\Insurance\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\BookingRevenueAccount;
use Modules\Accounting\Services\JournalService;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Modules\Insurance\Models\PatientCashEntry;
use Modules\Insurance\Services\InsuranceAuditService;

class CollectPatientCashEntryAction
{
    public function __construct(
        private readonly JournalService $journal,
        private readonly AccountResolver $accounts,
        private readonly BookingRevenueAccount $revenueAccount,
        private readonly InsuranceAuditService $audit,
    ) {}

    /**
     * Collect what the patient owes on a service their insurer does not cover.
     *
     * The money is added to the booking's `paid_amount` as well as the ledger:
     * every re-sync aligns the posted revenue with `paid_amount`, so a
     * collection missing from it was reversed out of the till.
     *
     * @throws ValidationException
     */
    public function execute(PatientCashEntry $entry, User $user): PatientCashEntry
    {
        return DB::transaction(function () use ($entry, $user): PatientCashEntry {
            $entry = PatientCashEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if ($entry->status !== 'due') {
                throw ValidationException::withMessages(['entry' => 'تم تحصيل هذا المبلغ من قبل.']);
            }

            $booking = Booking::whereKey($entry->booking_id)->lockForUpdate()->firstOrFail();
            $amount = (float) $entry->amount;
            $alreadyPaid = (float) $booking->paid_amount;

            if ($booking->status instanceof CancelledState) {
                throw ValidationException::withMessages(['entry' => 'الحجز ملغي — لا يمكن تحصيل مبلغ عليه.']);
            }

            // Already taken in full on the booking's pay screen: the same money.
            if ($alreadyPaid > 0 && $alreadyPaid >= round((float) $booking->price - (float) $booking->discount, 2)) {
                throw ValidationException::withMessages(['entry' => 'الحجز مسدد بالكامل بالفعل — لم يتم تسجيل التحصيل.']);
            }

            $entry->update(['status' => 'paid', 'collected_by' => $user->id, 'collected_at' => now()]);

            $this->journal->record([
                'date' => today(),
                'description' => $entry->description,
                'debit_account_id' => $this->accounts->id(AccountCode::CASH),
                'credit_account_id' => $this->revenueAccount->idFor($booking),
                'amount' => $amount,
                'source' => JournalSource::BOOKING,
                'reference' => $booking->file_no,
                'idempotency_key' => "patient_cash:{$entry->id}",
                'booking_id' => $booking->id,
            ]);

            $paidTotal = round($alreadyPaid + $amount, 2);
            $booking->update([
                // The insurer covers none of it: an insurer share left here would make
                // the next edit cut the collected amount down to a net due of the rest.
                'ins_amount' => 0,
                'paid_amount' => $paidTotal,
                'pay_status' => $paidTotal >= round((float) $booking->price - (float) $booking->discount, 2) ? PayStatus::Paid : PayStatus::Partial,
            ]);

            $this->audit->record('cash_collection', 'تحصيل نقدي للمريض: '.number_format($amount), $user);

            return $entry;
        });
    }
}
