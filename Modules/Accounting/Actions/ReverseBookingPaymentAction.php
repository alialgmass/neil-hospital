<?php

namespace Modules\Accounting\Actions;

use Illuminate\Database\Eloquent\Builder;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Actions\SyncDoctorDebtAction;

class ReverseBookingPaymentAction
{
    public function __construct(
        private readonly JournalService $journalService,
    ) {}

    /**
     * Reverse all accounting entries previously posted for a booking:
     * revenue entries, the development-fund transfer, any accrued doctor
     * dues tied to it AND the debt it put on the doctor. Called when a booking is cancelled or deleted. No-ops gracefully
     * if nothing was posted, and skips entries already reversed (idempotent —
     * safe to call twice).
     *
     * Always reverses using the ORIGINAL entry's amount/accounts — never
     * recalculates today's values. The treasury follows: reversing a cash
     * (1010) entry records the refund / the fee's return to the main till
     * through CashTreasuryMirror; card/transfer entries only touch 1020.
     */
    public function execute(Booking $booking): void
    {
        $today = today()->toDateString();
        $reversalRef = 'REV-'.$booking->file_no;
        $bookingDetails = [
            'ملف' => $booking->file_no,
            'المريض' => $booking->patient_name,
            'الخدمة' => $booking->service_name,
            'القسم' => $booking->dept,
        ];

        $entries = JournalEntry::where(fn (Builder $query) => $query
            ->whereIn('source', [
                JournalSource::BOOKING->value,
                JournalSource::AUTO_BOOKING->value,
                JournalSource::DOCTOR_SHIFT->value,
            ])
            ->orWhere('idempotency_key', 'like', SyncDoctorDebtAction::KEY_PREFIX.':%')
            ->orWhere('idempotency_key', 'like', 'doctor_delegation_entitlement:%'))
            ->where('reference', $booking->file_no)
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->get();

        foreach ($entries as $entry) {
            $this->journalService->reverse(
                entry: $entry,
                reversalSource: JournalSource::REVERSAL,
                reference: $reversalRef,
                description: JournalNarration::make('عكس قيد — إلغاء حجز', [
                    ...$bookingDetails,
                    'المبلغ' => JournalNarration::money($entry->amount),
                    'البيان الأصلي' => $entry->description,
                ]),
                date: $today,
            );
        }
    }
}
