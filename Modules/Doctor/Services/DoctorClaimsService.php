<?php

namespace Modules\Doctor\Services;

use App\Enums\Department;
use App\Enums\EyeSide;
use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Actions\AutoPostDevelopmentFeeAction;
use Modules\Accounting\Models\JournalEntry;
use Modules\Admin\Models\Setting;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Modules\Booking\States\CompletedElectronicState;
use Modules\Booking\States\CompletedState;
use Modules\Doctor\Actions\SyncDoctorDebtAction;
use Modules\Doctor\Enums\DelegationRole;
use Modules\Doctor\Enums\DelegationStatus;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorEntitlement;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Strategies\DoctorShare\DoctorShareContext;
use Modules\Doctor\Strategies\DoctorShare\DoctorShareStrategyResolver;
use Modules\Insurance\States\ClosedState;
use Modules\Insurance\States\PaidState;

class DoctorClaimsService
{
    /** When a partial payment started leaving a debt on the doctor (settings row, set by its migration). */
    public const PARTIAL_DEBT_START_SETTING = 'doctor_partial_debt_since';

    /**
     * Per-booking rows preloaded by batch() — null outside a batch.
     *
     * @var array{bookingIds: array<string, int>, delegations: array<string, list<object>>, surgeries: array<string, object>, paidClaims: array<string, int>, devFeeFiles: array<string, bool>}|null
     */
    private ?array $batch = null;

    public function __construct(
        private readonly DoctorShareStrategyResolver $shareStrategies,
        private readonly DoctorShareLookup $shareLookup,
    ) {}

    /**
     * Calculate doctor's total entitlement for a period.
     * Each case's share comes from its DoctorShareStrategy.
     */
    public function calculateClaims(string $doctorId, ?string $from, ?string $to): array
    {
        $doctor = Doctor::findOrFail($doctorId);

        $bookings = DB::table('bookings')
            ->where('doctor_id', $doctorId)
            ->whereNotIn('status', ['cancelled'])
            ->when($from, fn ($q) => $q->whereDate('visit_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('visit_date', '<=', $to))
            ->orderByDesc('visit_date')
            ->orderByDesc('created_at')
            ->get();

        // Insurance / contract bookings are settled through a persisted
        // doctor entitlement — take its amount and never re-compute a share
        // for them (that would double-count).
        $entitlements = DB::table('doctor_entitlements')
            ->where('doctor_id', $doctorId)
            ->whereIn('status', ['pending', 'settled'])
            ->pluck('amount', 'booking_id');

        return $this->batch($bookings, [$doctorId], fn (): array => $this->buildClaims(
            $doctor, $from, $to, $bookings, $entitlements,
        ));
    }

    /**
     * Run $callback with the delegations, surgeries, settled lab claims and
     * share-lookup rows of the given bookings preloaded, so the per-booking
     * share calculation inside it costs no extra queries. Results are
     * identical to the unbatched path.
     *
     * @template TResult
     *
     * @param  iterable<int, object>  $bookings
     * @param  iterable<int, string|null>  $doctorIds
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function batch(iterable $bookings, iterable $doctorIds, Closure $callback): mixed
    {
        if ($this->batch !== null) {
            return $callback();
        }

        $bookings = collect($bookings);
        $bookingIds = $bookings->pluck('id')->filter()->unique()->values();

        $delegations = [];
        $surgeries = [];
        $paidClaims = [];

        foreach ($bookingIds->chunk(500) as $chunk) {
            DB::table('booking_doctor_delegations')
                ->leftJoin('doctors', 'doctors.id', '=', 'booking_doctor_delegations.doctor_id')
                ->whereIn('booking_doctor_delegations.booking_id', $chunk->all())
                ->where('booking_doctor_delegations.status', '!=', DelegationStatus::Void->value)
                ->orderBy('booking_doctor_delegations.id')
                ->get([
                    'booking_doctor_delegations.booking_id',
                    'booking_doctor_delegations.role',
                    'booking_doctor_delegations.amount',
                    'doctors.name as doctor_name',
                ])
                ->each(function (object $row) use (&$delegations): void {
                    $delegations[$row->booking_id][] = $row;
                });

            DB::table('surgeries')
                ->whereIn('booking_id', $chunk->all())
                ->get(['booking_id', 'supplies_used', 'supply_total'])
                ->each(function (object $row) use (&$surgeries): void {
                    $surgeries[$row->booking_id] ??= $row;
                });

            DB::table('insurance_claims')
                ->whereIn('booking_id', $chunk->all())
                ->whereIn('status', [PaidState::$name, ClosedState::$name])
                ->pluck('booking_id')
                ->each(function (string $bookingId) use (&$paidClaims): void {
                    $paidClaims[$bookingId] = 1;
                });
        }

        // Private bookings last paid by card / transfer: the fund's fee still
        // stands when an earlier instalment was cash (see isDevFeeCharged()).
        $devFeeFiles = $bookings
            ->filter(fn (object $booking): bool => isset($booking->file_no, $booking->pay_method)
                && ! in_array($this->payMethodOf($booking), [null, PayMethod::Cash, PayMethod::Insurance, PayMethod::Contract], true))
            ->mapWithKeys(fn (object $booking): array => [(string) $booking->file_no => false])
            ->all();

        foreach (array_chunk(array_map(strval(...), array_keys($devFeeFiles)), 500) as $chunk) {
            foreach ($this->liveDevFeeEntries()->whereIn('reference', $chunk)->pluck('reference') as $fileNo) {
                $devFeeFiles[$fileNo] = true;
            }
        }

        $doctorIds = collect($doctorIds)->merge($bookings->pluck('doctor_id'))->filter()->unique()->values();

        $this->batch = [
            'bookingIds' => $bookingIds->flip()->all(),
            'delegations' => $delegations,
            'surgeries' => $surgeries,
            'paidClaims' => $paidClaims,
            'devFeeFiles' => $devFeeFiles,
        ];

        try {
            return $this->shareLookup->batch($bookings, $doctorIds, $callback);
        } finally {
            $this->batch = null;
        }
    }

    /** Whether batch() preloaded this booking's rows. */
    private function isBatched(string $bookingId): bool
    {
        return $this->batch !== null && isset($this->batch['bookingIds'][$bookingId]);
    }

    /**
     * @param  Collection<int, object>  $bookings
     * @param  Collection<string, mixed>  $entitlements
     */
    private function buildClaims(Doctor $doctor, ?string $from, ?string $to, Collection $bookings, Collection $entitlements): array
    {
        $doctorId = $doctor->id;
        $rows = [];
        $totalDrShare = 0.0;
        $totalDebtDeducted = 0.0;
        $totalExpected = 0.0;

        foreach ($bookings as $booking) {
            // Computed from the booking as it stands now, so collecting,
            // cancelling or editing it moves its share and its debt too.
            ['share' => $drShare, 'debt' => $debt] = $entitlements->has($booking->id) && ! $this->isWrittenOff($booking)
                ? ['share' => round((float) $entitlements[$booking->id], 2), 'debt' => 0.0]
                : $this->caseFigures($doctor, $booking);
            // The period's debt is deducted from the period total
            // (debt_deducted), never shown against an individual case.
            $totalDebtDeducted += $debt;
            $totalDrShare += $drShare;

            $isEarned = $this->isEarned($booking);
            $totalExpected += $isEarned ? 0.0 : $drShare;

            $delegatedTotal = $this->delegatedTotal($booking->id);
            $delegationLines = $this->delegationBreakdown($booking->id);

            $row = [
                'booking_id' => $booking->id,
                'file_no' => $booking->file_no,
                'patient_name' => $booking->patient_name,
                'date' => $booking->visit_date,
                'dept' => $booking->dept,
                'service' => $booking->service_name,
                'paid' => (float) $booking->paid_amount,
                'ins_amount' => (float) $booking->ins_amount,
                'is_insurance' => $booking->pay_method === PayMethod::Insurance->value,
                'dr_share' => $drShare,
                // Not payable yet: nothing collected, or the case is not done.
                'is_expected' => ! $isEarned && $drShare > 0,
                'debt_incurred' => $debt,
                // Delegated/anesthesia fees withheld from this booking's own
                // share. The receipt needs this to make its arithmetic add
                // up: dr_share is already net of it, so without the
                // figure the supplies line alone looks like it explains the
                // whole gap between what the patient paid and the gross.
                'delegated_total' => round($delegatedTotal, 2),
                'delegation_lines' => $delegationLines,
            ];

            if (in_array($booking->dept, ['surgery', 'lasik'])) {
                $surgery = $this->isBatched($booking->id)
                    ? ($this->batch['surgeries'][$booking->id] ?? null)
                    : DB::table('surgeries')
                        ->where('booking_id', $booking->id)
                        ->first(['supplies_used', 'supply_total']);

                $row['supplies'] = $surgery
                    ? (json_decode($surgery->supplies_used ?? '[]', true) ?? [])
                    : [];
                $row['supply_total'] = $surgery ? (float) $surgery->supply_total : 0.0;
            }

            $rows[] = $row;
        }

        // Delegated / anesthesia dues: this doctor earned these as a second
        // party on someone else's booking (bookings.doctor_id != $doctorId),
        // so they never appear in the loop above. The amount is a fixed,
        // pre-declared fee per line — never recomputed from booking fields.
        $delegationRows = DB::table('booking_doctor_delegations')
            ->join('bookings', 'bookings.id', '=', 'booking_doctor_delegations.booking_id')
            ->where('booking_doctor_delegations.doctor_id', $doctorId)
            ->where('booking_doctor_delegations.status', '!=', DelegationStatus::Void->value)
            ->where('bookings.status', '!=', CancelledState::$name)
            ->when($from, fn ($q) => $q->whereDate('bookings.visit_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('bookings.visit_date', '<=', $to))
            ->orderByDesc('bookings.visit_date')
            ->get([
                'booking_doctor_delegations.booking_id',
                'booking_doctor_delegations.role',
                'booking_doctor_delegations.service_name',
                'booking_doctor_delegations.amount',
                'booking_doctor_delegations.status',
                'bookings.file_no',
                'bookings.patient_name',
                'bookings.visit_date',
                'bookings.dept',
                'bookings.pay_method',
                'bookings.pay_status',
                'bookings.paid_amount',
                'bookings.status as booking_status',
            ]);

        foreach ($delegationRows as $delegation) {
            $drShare = round((float) $delegation->amount, 2);
            $totalDrShare += $drShare;

            $isEarned = $this->isEarned((object) [...(array) $delegation, 'status' => $delegation->booking_status]);
            $totalExpected += $isEarned ? 0.0 : $drShare;

            $rows[] = [
                'booking_id' => $delegation->booking_id,
                'file_no' => $delegation->file_no,
                'patient_name' => $delegation->patient_name,
                'date' => $delegation->visit_date,
                'dept' => $delegation->dept,
                'service' => $delegation->service_name,
                'paid' => null,
                'ins_amount' => null,
                'is_insurance' => $delegation->pay_method === PayMethod::Insurance->value,
                'dr_share' => $drShare,
                'is_expected' => ! $isEarned,
                'delegated_total' => 0.0,
                'delegation_lines' => [],
                'role' => $delegation->role,
                'delegation_status' => $delegation->status,
            ];
        }

        return $this->buildClaimsResult($doctor, $from, $to, $totalDrShare, $totalDebtDeducted, $totalExpected, $rows);
    }

    /**
     * The case's share may be paid out: the patient's money came in (or the
     * case was closed out) and a surgery is done; an insurance / contract case
     * is done. Anything else is only expected — it is not in the ledger yet
     * and a payout on it would leave the doctor in debit.
     *
     * @param  object  $booking  a bookings table row
     */
    private function isEarned(object $booking): bool
    {
        $isCompleted = in_array((string) $booking->status, [CompletedState::$name, CompletedElectronicState::$name], true);

        if ($this->isThirdPartyRow($booking)) {
            return $isCompleted;
        }

        if ($booking->dept === Department::Surgery->value && ! $isCompleted) {
            return false;
        }

        return (float) $booking->paid_amount > 0 || $booking->pay_status === PayStatus::Paid->value;
    }

    /**
     * Sum of delegated/anesthesia doctors' declared fees for this booking —
     * subtracted from the primary doctor's own share so the same fee is
     * never paid twice (see computeDrShare() / computeShareForPayment()).
     */
    public function delegatedTotal(string $bookingId): float
    {
        if ($this->isBatched($bookingId)) {
            return (float) collect($this->batch['delegations'][$bookingId] ?? [])->sum(fn (object $row): float => (float) $row->amount);
        }

        return (float) DB::table('booking_doctor_delegations')
            ->where('booking_id', $bookingId)
            ->where('status', '!=', DelegationStatus::Void->value)
            ->sum('amount');
    }

    /**
     * The same delegated fees as delegatedTotal(), but broken out per role and
     * per doctor so the case receipt can show what the withheld amount is
     * made of instead of a single anonymous number. Same Void exclusion, so
     * the parts always add up to the total deducted.
     *
     * @return array<int, array{role: string, role_label: string, amount: float, doctor_name: string|null}>
     */
    public function delegationBreakdown(string $bookingId): array
    {
        $rows = $this->isBatched($bookingId) ? collect($this->batch['delegations'][$bookingId] ?? []) : DB::table('booking_doctor_delegations')
            ->leftJoin('doctors', 'doctors.id', '=', 'booking_doctor_delegations.doctor_id')
            ->where('booking_doctor_delegations.booking_id', $bookingId)
            ->where('booking_doctor_delegations.status', '!=', DelegationStatus::Void->value)
            ->orderBy('booking_doctor_delegations.id')
            ->get([
                'booking_doctor_delegations.role',
                'booking_doctor_delegations.amount',
                'doctors.name as doctor_name',
            ]);

        return $rows->map(fn (object $row): array => [
            'role' => $row->role instanceof BackedEnum ? $row->role->value : (string) $row->role,
            'role_label' => DelegationRole::tryFrom((string) $row->role)?->label() ?? (string) $row->role,
            'amount' => (float) $row->amount,
            'doctor_name' => $row->doctor_name,
        ])->all();
    }

    /**
     * Supplies actually consumed on this case. Both individually-picked items
     * and بنود (SupplyBundle) are merged into supply_total by
     * SurgeryService::recordSupplies(), so this single figure covers both.
     */
    public function supplyTotalFor(string $bookingId): float
    {
        return $this->shareLookup->supplyTotal($bookingId);
    }

    /** The service's own price for the booked side, or its fixed center value. */
    public function centerPriceFor(?string $serviceId, EyeSide|string|null $eyeSide = null): ?float
    {
        return $this->shareLookup->centerPrice($serviceId, $eyeSide);
    }

    /**
     * An insurance/contract case is settled through its claim, so whatever is
     * uncollected is the insurer's receivable, never the doctor's debt. Judged
     * by the insurer link as well as pay_method: the pay screen can overwrite
     * pay_method with "cash" on a booking that still belongs to an insurer.
     */
    public function isInsuranceCase(Booking $booking): bool
    {
        return $booking->pay_method->isThirdParty() || filled($booking->ins_company_id);
    }

    /** What is still expected to be collected on this booking. */
    private function outstandingFor(Booking $booking): float
    {
        return max(0.0,
            (float) $booking->price
            - (float) $booking->discount
            - (float) $booking->ins_amount
            - (float) $booking->paid_amount
        );
    }

    /**
     * What a doctor earns from a direct-pay case and what the case puts on
     * them — the one place both the claims screen and the ledger's debt entry
     * read it from.
     *
     * - still open with nothing collected: the full share expected, no debt;
     * - collected in full: the share of what was collected (more or less than
     *   the price when the patient overpaid or had a discount), no debt —
     *   unless a surgery's supplies and delegated fees cost more than what was
     *   collected: the excess is debt;
     * - closed out with nothing collected: no share, the case's cost is debt;
     * - partly collected: the share of what was collected, and the cost still
     *   uncollected is debt until the patient pays it.
     *
     * A partly collected case already paid out before partial debts were
     * introduced stays as it was paid (see isSettledUnderFormerRule()).
     *
     * @param  object  $booking  a Booking model or a bookings table row
     * @return array{share: float, debt: float}
     */
    public function caseFigures(Doctor $doctor, object $booking): array
    {
        $isPartlyCollected = $this->isPartlyCollected($booking);

        $model = $booking instanceof Booking ? $booking : (new Booking)->newFromBuilder((array) $booking);

        if (! $isPartlyCollected && ! $this->isWrittenOff($booking)) {
            return [
                'share' => $this->fullyCollectedShare($doctor, $booking, $model),
                'debt' => $this->costAboveCollection($booking, $model),
            ];
        }

        $debt = $this->uncollectedCost($model);

        if ($this->isSettledUnderFormerRule($model)) {
            $booked = $this->bookedDebt($model);

            if ($isPartlyCollected && $booked <= 0) {
                return ['share' => round($this->computeDrShare($doctor, $this->asRow($booking)), 2), 'debt' => 0.0];
            }

            $debt = $booked > 0 ? min($debt, $booked) : $debt;
        }

        return [
            'share' => $isPartlyCollected
                ? round($this->computeShareForPayment($doctor, $model, (float) $model->paid_amount, true), 2)
                : 0.0,
            'debt' => $debt,
        ];
    }

    /**
     * A surgery the patient paid in full, whose supplies and delegated fees
     * cost more than the money collected (supplies added after the payment,
     * typically): the excess is the doctor's. A case in a period paid out
     * under the former rules keeps the figure it was paid on.
     */
    private function costAboveCollection(object $booking, Booking $model): float
    {
        if ($model->dept !== Department::Surgery
            || (float) $model->paid_amount <= 0
            || $this->isCancelled($booking)
            || $this->isThirdPartyRow($booking)) {
            return 0.0;
        }

        $excess = $this->uncollectedCost($model);

        return $excess > 0 && $this->isSettledUnderFormerRule($model)
            ? min($excess, $this->bookedDebt($model))
            : $excess;
    }

    /**
     * The ledger accrues the share of the money that actually came in, so once
     * there is any the statement shows the same figure. A case in a period
     * paid out under the former rules keeps the figure it was paid on.
     */
    private function fullyCollectedShare(Doctor $doctor, object $booking, Booking $model): float
    {
        $share = round($this->computeDrShare($doctor, $this->asRow($booking)), 2);

        if ((float) $model->paid_amount <= 0 || $model->pay_method === PayMethod::Insurance || $this->isCancelled($booking)) {
            return $share;
        }

        $collectedShare = round($this->computeShareForPayment($doctor, $model, (float) $model->paid_amount, true), 2);

        return $collectedShare === $share || $this->isSettledUnderFormerRule($model) ? $share : $collectedShare;
    }

    /** computeDrShare() reads the bookings table row shape. */
    private function asRow(object $booking): object
    {
        return $booking instanceof Booking ? (object) $booking->getAttributes() : $booking;
    }

    /**
     * Money came in on a direct-pay case, but less than the patient owes.
     */
    private function isPartlyCollected(object $booking): bool
    {
        $paid = (float) $booking->paid_amount;

        return $paid > 0
            && ! $this->isCancelled($booking)
            && ! $this->isThirdPartyRow($booking)
            && blank($booking->ins_company_id)
            && round((float) $booking->price - (float) $booking->discount - (float) $booking->ins_amount - $paid, 2) > 0;
    }

    /**
     * The case belongs to a period paid out before a partial payment left a
     * debt (2026-12-25): that period is closed, its figures stay as paid.
     */
    private function isSettledUnderFormerRule(Booking $booking): bool
    {
        $ruleStart = Setting::getValue(self::PARTIAL_DEBT_START_SETTING);

        return $ruleStart !== null
            && $booking->visit_date !== null
            && DoctorPayment::where('doctor_id', $booking->doctor_id)
                ->where('created_at', '<', $ruleStart)
                ->whereDate('period_from', '<=', $booking->visit_date)
                ->whereDate('period_to', '>=', $booking->visit_date)
                ->exists();
    }

    /** The case's debt standing in the ledger. */
    private function bookedDebt(Booking $booking): float
    {
        return round((float) JournalEntry::where('reference', $booking->file_no)
            ->where('idempotency_key', 'like', SyncDoctorDebtAction::KEY_PREFIX.":{$booking->file_no}:%")
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->sum('amount'), 2);
    }

    /** The case's supplies nothing collected has covered yet. */
    public function uncollectedSupplies(Booking $booking): float
    {
        return max(0.0, round($this->supplyTotalFor($booking->id) - (float) $booking->paid_amount, 2));
    }

    /**
     * The supplies taken off the doctor's share of a surgery: sold to them,
     * so they are the center's supplies revenue (4070).
     */
    public function suppliesWithheld(Booking $booking): float
    {
        $paid = (float) $booking->paid_amount;

        if ($booking->dept !== Department::Surgery
            || $paid <= 0
            || $booking->pay_method === PayMethod::Insurance
            || ($booking->pay_method->isThirdParty() && DoctorEntitlement::where('booking_id', $booking->id)->exists())) {
            return 0.0;
        }

        return round(min($this->supplyTotalFor($booking->id), $this->netPaymentBase($booking, $paid, true)), 2);
    }

    /**
     * What an uncollected case puts on the doctor — only the cost the
     * booking actually assigns to them, never more than that.
     *
     * surgery     — supplies (items + بنود) at their selling price and the
     *               delegated/anesthesia doctors' declared fees: exactly what
     *               the share calculation deducts.
     * laser/lasik — the center's price for the booked side, less the
     *               development-fund fee.
     *
     * These are owed in full whatever price was agreed with the patient (a
     * surgery booked at 0 still consumed its supplies); whatever was already
     * collected is netted off. The development-fund fee of a case nothing was
     * collected on is never part of it: it was never collected, so it is
     * nobody's debt. Once something is collected the fund took its fee out of
     * that money, so what the patient still owes is owed in full.
     * Departments without a rule of their own (clinic/labs) and services with
     * no configured center price keep the legacy rule: what is still
     * outstanding, less an uncollected development-fund fee.
     */
    public function uncollectedCost(Booking $booking): float
    {
        if ($this->isInsuranceCase($booking)) {
            return 0.0;
        }

        $dept = $booking->dept->value;

        // Pentacam never generates a doctor fee (see NoShareStrategy), so
        // there is nothing for a zero payment to assign to the doctor.
        if ($dept === Department::Pentacam->value) {
            return 0.0;
        }

        $collected = (float) $booking->paid_amount;
        $uncollectedDevFee = $collected > 0 ? 0.0 : $this->shareLookup->devFee($booking->service_id);

        if ($dept === Department::Surgery->value) {
            return max(0.0, round($this->supplyTotalFor($booking->id) + $this->delegatedTotal($booking->id) - $collected, 2));
        }

        if (in_array($dept, [Department::Laser->value, Department::Lasik->value], true)) {
            $centerPrice = $this->centerPriceFor($booking->service_id, $booking->eye_side);

            if ($centerPrice !== null) {
                return max(0.0, round($centerPrice - $uncollectedDevFee - $collected, 2));
            }
        }

        $outstanding = $this->outstandingFor($booking);

        return max(0.0, round($outstanding - $uncollectedDevFee, 2));
    }

    /**
     * Doctor's share of a single payment increment on a booking, using the same
     * DoctorShareStrategy set as calculateClaims(). Fixed/insurance fees (flat "per case"
     * amounts) are attributed to the first payment only; percentage-based and
     * surgery/lasik supply-deduction fees are prorated across each payment.
     */
    public function computeShareForPayment(Doctor $doctor, Booking $booking, float $paymentAmount, bool $isFirstPayment): float
    {
        if ($this->isDuesDeferredUntilClaimSettled($booking)) {
            return 0.0;
        }

        $share = $this->doComputeShareForPayment($doctor, $booking, $paymentAmount, $isFirstPayment);

        if (! $isFirstPayment) {
            return $share;
        }

        // Whatever was delegated to another doctor (see
        // SyncBookingDoctorDelegationsAction) is never paid to the primary
        // doctor too — deducted from the first payment only, mirroring the
        // supply-cost deduction in SurgerySuppliesStrategy.
        return max(0.0, round($share - $this->delegatedTotal($booking->id), 2));
    }

    private function doComputeShareForPayment(Doctor $doctor, Booking $booking, float $paymentAmount, bool $isFirstPayment): float
    {
        // Insurance / contract bookings that carry a persisted entitlement accrue
        // the doctor's share up front through it, not per cash payment. Bookings
        // with no entitlement (e.g. created before this feature, or no fee
        // configured) keep the legacy payment-time accrual unchanged.
        if ($booking->pay_method->isThirdParty()
            && DoctorEntitlement::where('booking_id', $booking->id)->exists()) {
            return 0.0;
        }

        // The development-fund fee comes off the collected amount BEFORE the
        // doctor's share is computed (cash bookings only, once per booking —
        // see AutoPostDevelopmentFeeAction, which carves it out of revenue
        // into 2080).
        $netAmount = $this->netPaymentBase($booking, $paymentAmount, $isFirstPayment);

        return $this->shareFor(DoctorShareContext::for($doctor, $booking, $netAmount, $isFirstPayment));
    }

    /** Gross share by whichever strategy fits the booking — both calculation paths end here. */
    private function shareFor(DoctorShareContext $context): float
    {
        return $this->shareStrategies->resolve($context)->calculate($context);
    }

    /**
     * Subtract the booking's development-fund fee once from the amount the
     * doctor's share is computed on — cash collections only, and only on the
     * first payment (callers pass the cumulative paid amount as a "first"
     * payment, so the fee still comes off exactly once).
     */
    private function netPaymentBase(Booking $booking, float $amount, bool $isFirstPayment): float
    {
        if (! $isFirstPayment || ! $this->isDevFeeCharged($booking)) {
            return $amount;
        }

        return max(0, $amount - $this->shareLookup->devFee($booking->service_id));
    }

    /**
     * The fund takes its fee from a private booking collected in cash — also
     * when only the first instalment was cash and the rest came by card, in
     * which case the fee's own entry is what tells.
     */
    private function isDevFeeCharged(object $booking): bool
    {
        $payMethod = $this->payMethodOf($booking);

        if ($payMethod === PayMethod::Cash) {
            return true;
        }

        if ($payMethod === null || $payMethod->isThirdParty()) {
            return false;
        }

        return $this->batch['devFeeFiles'][(string) $booking->file_no]
            ?? $this->liveDevFeeEntries()->where('reference', $booking->file_no)->exists();
    }

    /** @return Builder<JournalEntry> */
    private function liveDevFeeEntries(): Builder
    {
        return JournalEntry::query()
            ->where('idempotency_key', 'like', AutoPostDevelopmentFeeAction::KEY_PREFIX.':%')
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id');
    }

    private function payMethodOf(object $booking): ?PayMethod
    {
        return $booking->pay_method instanceof PayMethod ? $booking->pay_method : PayMethod::tryFrom((string) $booking->pay_method);
    }

    /**
     * Labs insurance cases: the doctor's due is only recognised once the
     * insurance claim is settled (paid) — until then it is held back from
     * every claims figure. Accepts a Booking model or a bookings table row.
     */
    public function isDuesDeferredUntilClaimSettled(object $booking): bool
    {
        $dept = $booking->dept instanceof BackedEnum ? $booking->dept->value : $booking->dept;
        $payMethod = $booking->pay_method instanceof BackedEnum ? $booking->pay_method->value : $booking->pay_method;

        if ($dept !== Department::Labs->value || $payMethod !== PayMethod::Insurance->value) {
            return false;
        }

        if ($this->isBatched($booking->id)) {
            return ! isset($this->batch['paidClaims'][$booking->id]);
        }

        return ! DB::table('insurance_claims')
            ->where('booking_id', $booking->id)
            ->whereIn('status', [PaidState::$name, ClosedState::$name])
            ->exists();
    }

    /**
     * What the doctor will be owed on an insurance booking once its claim is
     * settled — the per-service entitlement fee (same rule as
     * SyncDoctorEntitlementAction), net of delegated fees.
     */
    public function insuranceEntitlementAmount(Doctor $doctor, object $booking): float
    {
        $fee = $this->shareLookup->insuranceFee($doctor, $booking->service_id);

        return max(0.0, round($fee - $this->delegatedTotal($booking->id), 2));
    }

    public function computeDrShare(Doctor $doctor, object $booking): float
    {
        if ($this->isDuesDeferredUntilClaimSettled($booking)) {
            return 0.0;
        }

        $share = $this->doComputeDrShare($doctor, $booking);

        // Whatever was delegated to another doctor (see
        // SyncBookingDoctorDelegationsAction) is never paid to the primary
        // doctor too.
        return max(0.0, round($share - $this->delegatedTotal($booking->id), 2));
    }

    private function doComputeDrShare(Doctor $doctor, object $booking): float
    {
        // booking->price is the authoritative base, not the service's list
        // price: a patient discount must come out of the doctor's own share,
        // never out of the hospital's fixed cut (see LaserFixedHospitalRevenueTest).
        $paid = (float) $booking->price;

        // Laser/Lasik: the patient pays above the service's own price and the
        // doctor keeps whatever is left after the service price
        // (see computeShareForPayment()). booking->price is that service
        // price, so the share must come from what was actually collected —
        // otherwise it always nets to 0.
        if (in_array($booking->dept, [Department::Laser->value, Department::Lasik->value], true)) {
            $paid = max($paid, (float) ($booking->paid_amount ?? 0));
        }

        // The development-fund fee comes off the collected amount BEFORE the
        // doctor's share is computed (cash collections only). Fixed/flat fee
        // amounts are unaffected since they don't derive from $paid.
        $netPaid = $this->isDevFeeCharged($booking)
            ? max(0, $paid - $this->shareLookup->devFee($booking->service_id ?? null))
            : $paid;

        return $this->shareFor(DoctorShareContext::for($doctor, $booking, $netPaid));
    }

    /**
     * A cash case closed out from the pay screen with nothing collected
     * (pay status paid, nothing paid): the patient will never pay, so the
     * cost the case assigns to the doctor is their debt.
     */
    public function isWrittenOff(object $booking): bool
    {
        $payStatus = $booking->pay_status instanceof PayStatus ? $booking->pay_status : PayStatus::tryFrom((string) $booking->pay_status);

        return ! $this->isCancelled($booking)
            && $payStatus === PayStatus::Paid
            && (float) $booking->paid_amount <= 0
            && ! $this->isThirdPartyRow($booking);
    }

    private function isCancelled(object $booking): bool
    {
        return (string) $booking->status === CancelledState::$name;
    }

    private function isThirdPartyRow(object $booking): bool
    {
        return $this->payMethodOf($booking)?->isThirdParty() ?? true;
    }

    /**
     * total_claims is the period's dues after the doctor's debt:
     * gross_claims (sum of every case's share) minus debt_deducted (the debt
     * of the period's own uncollected cases). Both it and net_due go below
     * zero when the doctor owes the hospital — a debt above the dues, or a
     * payout above them — and what is owed carries over to the next payouts
     * (see payable()).
     */
    private function buildClaimsResult(Doctor $doctor, ?string $from, ?string $to, float $grossTotal, float $periodDebt, float $expectedTotal, array $rows): array
    {
        $grossTotal = round($grossTotal, 2);
        $periodDebt = round($periodDebt, 2);
        $total = round($grossTotal - $periodDebt, 2);

        $paymentRecords = $this->paymentsForPeriod($doctor->id, $from, $to)
            ->orderByDesc('paid_at')
            ->get(['id', 'amount', 'paid_at', 'method', 'notes', 'treasury_entry_id']);

        $alreadyPaid = (float) $paymentRecords->sum('amount');

        return [
            'doctor' => [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'fee_type' => $doctor->fee_type->value,
                'debt_balance' => $periodDebt,
            ],
            'period_from' => $from,
            'period_to' => $to,
            'gross_claims' => $grossTotal,
            'debt_deducted' => $periodDebt,
            'total_claims' => $total,
            'paid_amount' => $alreadyPaid,
            'net_due' => round($total - $alreadyPaid, 2),
            // The part of net_due that cannot be paid out yet (see isEarned()).
            'expected_dues' => round($expectedTotal, 2),
            'rows' => $rows,
            'payments' => $paymentRecords->map(fn ($p) => [
                'id' => $p->id,
                'amount' => (float) $p->amount,
                'paid_at' => $p->paid_at->toDateString(),
                'method' => $p->method,
                'notes' => $p->notes,
                'treasury_entry_id' => $p->treasury_entry_id,
            ])->values()->toArray(),
        ];
    }

    /**
     * The most that may be paid to the doctor for a period: never more than
     * the period still owes them, nor than they are owed overall — so a debt
     * or an overpayment from another period comes off this one, and a part
     * of an already paid month is not paid again. Dues that are only expected
     * (see isEarned()) are left out of both.
     *
     * @return array{net_due: float, overall_net_due: float, expected_dues: float, payable: float}
     */
    public function payable(string $doctorId, ?string $from, ?string $to): array
    {
        $period = $this->calculateClaims($doctorId, $from, $to);
        $overall = $from === null && $to === null ? $period : $this->calculateClaims($doctorId, null, null);
        $netDue = round($period['net_due'] - $period['expected_dues'], 2);
        $overallNetDue = round($overall['net_due'] - $overall['expected_dues'], 2);

        return [
            'net_due' => $netDue,
            'overall_net_due' => $overallNetDue,
            'expected_dues' => $period['expected_dues'],
            'payable' => max(0.0, min($netDue, $overallNetDue)),
        ];
    }

    /**
     * The payouts that count against a period's dues: a payout made for a
     * stated period counts against that period, whenever it was paid (paying
     * November in December still settles November); one with no period
     * counts by its payment date.
     *
     * @return Builder<DoctorPayment>
     */
    public function paymentsForPeriod(string $doctorId, ?string $from, ?string $to): Builder
    {
        return DoctorPayment::query()
            ->where('doctor_id', $doctorId)
            ->where(function (Builder $query) use ($from, $to): void {
                $query
                    ->where(function (Builder $stated) use ($from, $to): void {
                        $stated->whereNotNull('period_from')
                            ->whereNotNull('period_to')
                            ->when($from, fn (Builder $q) => $q->whereDate('period_from', '>=', $from))
                            ->when($to, fn (Builder $q) => $q->whereDate('period_to', '<=', $to));
                    })
                    ->orWhere(function (Builder $unstated) use ($from, $to): void {
                        $unstated->where(fn (Builder $q) => $q->whereNull('period_from')->orWhereNull('period_to'))
                            ->when($from, fn (Builder $q) => $q->whereDate('paid_at', '>=', $from))
                            ->when($to, fn (Builder $q) => $q->whereDate('paid_at', '<=', $to));
                    });
            });
    }

    public function summarizeAll(?string $from, ?string $to): array
    {
        return Doctor::where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Doctor $doctor) => collect($this->calculateClaims($doctor->id, $from, $to))
                ->only(['doctor', 'total_claims', 'paid_amount', 'net_due', 'expected_dues'])
                ->toArray())
            ->values()
            ->toArray();
    }

    public function doctors()
    {
        return Doctor::where('is_active', true)->orderBy('name')->get(['id', 'name', 'fee_type', 'fee_value']);
    }
}
