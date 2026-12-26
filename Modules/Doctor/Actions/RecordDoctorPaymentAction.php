<?php

namespace Modules\Doctor\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Actions\AutoPostDoctorPaymentAction;
use Modules\Admin\Services\ActivityLogService;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Services\DoctorClaimsService;

class RecordDoctorPaymentAction
{
    public function __construct(
        private readonly ActivityLogService $activityLogService,
        private readonly AutoPostDoctorPaymentAction $autoPost,
        private readonly SettleDoctorEntitlementsAction $settleDoctorEntitlements,
        private readonly SyncDoctorDebtAction $syncDoctorDebt,
        private readonly DoctorClaimsService $doctorClaimsService,
    ) {}

    /**
     * @param  array{doctor_id: string, amount: float|int|string, period_from?: ?string, period_to?: ?string, paid_at: string, method: string, notes?: ?string, request_id?: ?string}  $data
     * @param  bool  $capAtNetDue  refuse a payout above what the doctor may be paid (every payout a person makes)
     * @param  bool  $postJournal  false when the cash already left through a treasury voucher's own journal entry
     *
     * @throws ValidationException when the payout is above the period's net due
     */
    public function execute(array $data, bool $capAtNetDue = false, bool $postJournal = true): DoctorPayment
    {
        return DB::transaction(function () use ($data, $capAtNetDue, $postJournal): DoctorPayment {
            $doctor = Doctor::whereKey($data['doctor_id'])->lockForUpdate()->firstOrFail();

            $requestId = $data['request_id'] ?? null;

            if ($requestId !== null) {
                $existing = DoctorPayment::withTrashed()->where('request_id', $requestId)->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            $isDebtSettlement = round((float) $data['amount'], 2) <= 0;

            if ($isDebtSettlement) {
                $this->ensureUnpostedDebt($doctor, $data);
            }

            if ($capAtNetDue) {
                $this->ensureWithinNetDue($doctor, $data);
            }

            $payment = DoctorPayment::create([
                ...$data,
                'created_by' => auth()->id(),
            ]);

            if ($postJournal) {
                $this->autoPost->execute($payment, $doctor->name);
            }
            $this->settleDoctorEntitlements->execute($payment);

            // Debts are booked as they arise; one from before that is booked now.
            $this->syncDoctorDebt->executeForPeriod($payment);

            $this->activityLogService->log(
                action: 'payment',
                module: 'doctor',
                recordId: $payment->id,
                description: $isDebtSettlement
                    ? "تسوية مديونية (دفعة صفر) للدكتور {$doctor->name} عن الفترة {$payment->period_from?->toDateString()} — {$payment->period_to?->toDateString()}"
                    : "صرف مستحقات للدكتور {$doctor->name}: {$payment->amount} ج",
            );

            return $payment;
        });
    }

    /**
     * A zero-amount payout only books the period's debt (when the debt ate
     * the whole dues): it needs a period that still has debt to post.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function ensureUnpostedDebt(Doctor $doctor, array $data): void
    {
        if (empty($data['period_from']) || empty($data['period_to'])) {
            throw ValidationException::withMessages([
                'amount' => 'دفعة الصفر (تسوية المديونية) تحتاج تحديد الفترة من/إلى.',
            ]);
        }

        if ($this->syncDoctorDebt->unpostedDebt($doctor->id, $data['period_from'], $data['period_to']) <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'لا توجد مديونية غير مرحّلة لهذه الفترة — المبلغ يجب أن يكون أكبر من صفر.',
            ]);
        }
    }

    /**
     * A doctor is never paid more than the period's net due, nor more than
     * they are owed overall — it blocks an overpayment, the same payout
     * recorded twice, and a payout while an older debt is still standing.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function ensureWithinNetDue(Doctor $doctor, array $data): void
    {
        $limits = $this->doctorClaimsService->payable(
            $doctor->id,
            $data['period_from'] ?? null,
            $data['period_to'] ?? null,
        );

        if (round((float) $data['amount'], 2) <= round($limits['payable'], 2)) {
            return;
        }

        throw ValidationException::withMessages([
            'amount' => $limits['overall_net_due'] < $limits['net_due']
                ? 'المبلغ أكبر من المتاح صرفه للطبيب ('.number_format($limits['payable'], 2).' ج) — صافي الفترة '.number_format($limits['net_due'], 2).' ج، لكن صافي حسابه الكلي '.number_format($limits['overall_net_due'], 2).' ج.'
                : 'المبلغ أكبر من صافي المستحق للطبيب عن الفترة ('.number_format($limits['payable'], 2).' ج). لا يمكن صرف أكثر من المستحق.',
        ]);
    }
}
