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
        private readonly PostDoctorDebtDeductionAction $postDoctorDebtDeduction,
        private readonly DoctorClaimsService $doctorClaimsService,
    ) {}

    /**
     * @param  array{doctor_id: string, amount: float|int|string, period_from?: ?string, period_to?: ?string, paid_at: string, method: string, notes?: ?string, request_id?: ?string}  $data
     * @param  bool  $capAtNetDue  refuse a payout above the period's net due (every payout a person makes)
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

            // The period's debt is booked now, as it is taken off the dues paid.
            $this->postDoctorDebtDeduction->execute($payment);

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

        if ($this->postDoctorDebtDeduction->unpostedDebt($doctor->id, $data['period_from'], $data['period_to']) <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'لا توجد مديونية غير مرحّلة لهذه الفترة — المبلغ يجب أن يكون أكبر من صفر.',
            ]);
        }
    }

    /**
     * A doctor is never paid more than the period's net due — it blocks both
     * an overpayment and the same payout recorded twice.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function ensureWithinNetDue(Doctor $doctor, array $data): void
    {
        $netDue = (float) $this->doctorClaimsService->calculateClaims(
            $doctor->id,
            $data['period_from'] ?? null,
            $data['period_to'] ?? null,
        )['net_due'];

        if (round((float) $data['amount'], 2) > round($netDue, 2)) {
            throw ValidationException::withMessages([
                'amount' => 'المبلغ أكبر من صافي المستحق للطبيب عن الفترة ('.number_format($netDue, 2).' ج). لا يمكن صرف أكثر من المستحق.',
            ]);
        }
    }
}
