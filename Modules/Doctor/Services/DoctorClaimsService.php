<?php

namespace Modules\Doctor\Services;

use App\Enums\Department;
use App\Enums\EyeSide;
use BackedEnum;
use Illuminate\Support\Facades\DB;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Enums\DebtEntryType;
use Modules\Doctor\Enums\DelegationRole;
use Modules\Doctor\Enums\DelegationStatus;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorEntitlement;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Strategies\DoctorShare\DoctorShareContext;
use Modules\Doctor\Strategies\DoctorShare\DoctorShareStrategyResolver;
use Modules\Insurance\States\PaidState;

class DoctorClaimsService
{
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

        // Per-booking debt already settled out of this doctor's share (see
        // Doctor::settleDebtForBooking()) — subtracted below so a booking
        // whose share was silently diverted to pay down old debt never
        // keeps showing as still "مستحق" (see DoctorDebtSettlement).
        $debtSettled = DB::table('doctor_debt_settlements')
            ->where('doctor_id', $doctorId)
            ->where('type', DebtEntryType::Settled->value)
            ->select('booking_id', DB::raw('SUM(amount) as total'))
            ->groupBy('booking_id')
            ->pluck('total', 'booking_id');

        // Bookings explicitly written off as doctor debt (a 0-payment pay
        // action — see PayBookingController::writeOffAsDoctorDebt()): the
        // whole price became a liability the doctor owes back, so nothing
        // from it is newly payable — never computed a normal share.
        $debtIncurred = DB::table('doctor_debt_settlements')
            ->where('doctor_id', $doctorId)
            ->where('type', DebtEntryType::Incurred->value)
            ->select('booking_id', DB::raw('SUM(amount) as total'))
            ->groupBy('booking_id')
            ->pluck('total', 'booking_id');

        // A written-off booking's own debt, absorbed when it arose by dues the
        // doctor had already earned (see Doctor::syncDebtForBooking()) —
        // deducted against that booking itself.
        $debtOffset = DB::table('doctor_debt_settlements')
            ->where('doctor_id', $doctorId)
            ->where('type', DebtEntryType::Offset->value)
            ->select('booking_id', DB::raw('SUM(amount) as total'))
            ->groupBy('booking_id')
            ->pluck('total', 'booking_id');

        $rows = [];
        $totalDrShare = 0.0;
        $totalDebtDeducted = 0.0;

        foreach ($bookings as $booking) {
            // Only a booking closed out via the 0-payment write-off is
            // "written off" (pay_status Paid with nothing ever collected) —
            // an ordinary still-open Unpaid booking with pending debt (see
            // CreateBookingAction) can still be paid normally later, and a
            // booking that started unpaid but was later paid in full has
            // paid_amount > 0, so both keep computing a real share.
            $writtenOff = $debtIncurred->has($booking->id)
                && $booking->pay_status === 'paid'
                && (float) $booking->paid_amount === 0.0;

            $grossShare = $writtenOff
                ? 0.0
                : ($entitlements->has($booking->id)
                    ? (float) $entitlements[$booking->id]
                    : $this->computeDrShare($doctor, $booking));
            // Debt settled at payment time is deducted from the period total
            // (debt_deducted), never shown against an individual case — the
            // case row always carries its full share.
            $totalDebtDeducted += $writtenOff ? 0.0 : min($grossShare, (float) ($debtSettled[$booking->id] ?? 0));
            $totalDebtDeducted += (float) ($debtOffset[$booking->id] ?? 0);
            $drShare = round($grossShare, 2);
            $totalDrShare += $drShare;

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
                'debt_incurred' => $writtenOff ? (float) $debtIncurred[$booking->id] : 0.0,
                // Delegated/anesthesia fees withheld from this booking's own
                // share. The receipt needs this to make its arithmetic add
                // up: dr_share is already net of it, so without the
                // figure the supplies line alone looks like it explains the
                // whole gap between what the patient paid and the gross.
                'delegated_total' => round($delegatedTotal, 2),
                'delegation_lines' => $delegationLines,
            ];

            if (in_array($booking->dept, ['surgery', 'lasik'])) {
                $surgery = DB::table('surgeries')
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
            ]);

        foreach ($delegationRows as $delegation) {
            $drShare = round((float) $delegation->amount, 2);
            $totalDebtDeducted += min($drShare, (float) ($debtSettled[$delegation->booking_id] ?? 0));
            $totalDrShare += $drShare;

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
                'delegated_total' => 0.0,
                'delegation_lines' => [],
                'role' => $delegation->role,
                'delegation_status' => $delegation->status,
            ];
        }

        return $this->buildClaimsResult($doctor, $from, $to, $totalDrShare, $totalDebtDeducted, $rows);
    }

    /**
     * Sum of delegated/anesthesia doctors' declared fees for this booking —
     * subtracted from the primary doctor's own share so the same fee is
     * never paid twice (see computeDrShare() / computeShareForPayment()).
     */
    public function delegatedTotal(string $bookingId): float
    {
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
        $rows = DB::table('booking_doctor_delegations')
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
     * What a zero-payment write-off puts on the doctor — only the cost the
     * booking actually assigns to them, never the whole uncollected price.
     *
     * surgery     — supplies (items + بنود) at their selling price and the
     *               delegated/anesthesia doctors' declared fees: exactly what
     *               the share calculation deducts.
     * laser/lasik — the center's price for the booked side.
     *
     * These are owed in full whatever price was agreed with the patient (a
     * surgery booked at 0 still consumed its supplies); whatever was already
     * collected is netted off. The development-fund fee is never part of it:
     * the fund is carved out of the center's revenue, not the doctor's share.
     * Departments without a rule of their own (clinic/labs) and services with
     * no configured center price keep the legacy rule: what is still
     * outstanding, less the development-fund fee (never collected either).
     */
    public function debtForZeroPayment(Booking $booking): float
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

        if ($dept === Department::Surgery->value) {
            return max(0.0, round($this->supplyTotalFor($booking->id) + $this->delegatedTotal($booking->id) - $collected, 2));
        }

        if (in_array($dept, [Department::Laser->value, Department::Lasik->value], true)) {
            $centerPrice = $this->centerPriceFor($booking->service_id, $booking->eye_side);

            if ($centerPrice !== null) {
                return max(0.0, round($centerPrice - $collected, 2));
            }
        }

        $outstanding = $this->outstandingFor($booking);
        $devFee = $this->shareLookup->devFee($booking->service_id);

        return $outstanding > 0.0 ? max(0.0, round($outstanding - $devFee, 2)) : 0.0;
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
     * doctor's share is computed on — cash bookings only, and only on the
     * first payment (callers pass the cumulative paid amount as a "first"
     * payment, so the fee still comes off exactly once).
     */
    private function netPaymentBase(Booking $booking, float $amount, bool $isFirstPayment): float
    {
        if (! $isFirstPayment || $booking->pay_method !== PayMethod::Cash) {
            return $amount;
        }

        return max(0, $amount - $this->shareLookup->devFee($booking->service_id));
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

        return ! DB::table('insurance_claims')
            ->where('booking_id', $booking->id)
            ->where('status', PaidState::$name)
            ->exists();
    }

    /**
     * What the doctor will be owed on an insurance booking once its claim is
     * settled — the per-service entitlement fee (same rule as
     * SyncDoctorEntitlementAction), net of delegated fees.
     */
    public function insuranceEntitlementAmount(Doctor $doctor, object $booking): float
    {
        $fee = $this->shareLookup->doctorFixedFee($doctor, $booking->service_id);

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
        // doctor's share is computed (cash bookings only). Fixed/flat fee
        // amounts are unaffected since they don't derive from $paid.
        $netPaid = $booking->pay_method === PayMethod::Cash->value
            ? max(0, $paid - $this->shareLookup->devFee($booking->service_id ?? null))
            : $paid;

        return $this->shareFor(DoctorShareContext::for($doctor, $booking, $netPaid));
    }

    /**
     * total_claims is the period's dues after the doctor's debt deduction:
     * gross_claims (sum of every case's full share) minus debt_deducted (all
     * debt settled out of this period's cases, applied to the total).
     */
    private function buildClaimsResult(Doctor $doctor, ?string $from, ?string $to, float $grossTotal, float $debtDeducted, array $rows): array
    {
        $grossTotal = round($grossTotal, 2);
        $debtDeducted = round(min($grossTotal, $debtDeducted), 2);
        $total = round($grossTotal - $debtDeducted, 2);

        $paymentRecords = DoctorPayment::where('doctor_id', $doctor->id)
            ->when($from, fn ($q) => $q->whereDate('paid_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('paid_at', '<=', $to))
            ->orderByDesc('paid_at')
            ->get(['id', 'amount', 'paid_at', 'method', 'notes']);

        $alreadyPaid = (float) $paymentRecords->sum('amount');

        return [
            'doctor' => [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'fee_type' => $doctor->fee_type->value,
                'debt_balance' => (float) $doctor->doctor_debt_balance,
            ],
            'period_from' => $from,
            'period_to' => $to,
            'gross_claims' => $grossTotal,
            'debt_deducted' => $debtDeducted,
            'total_claims' => $total,
            'paid_amount' => $alreadyPaid,
            'net_due' => max(0, $total - $alreadyPaid),
            'rows' => $rows,
            'payments' => $paymentRecords->map(fn ($p) => [
                'id' => $p->id,
                'amount' => (float) $p->amount,
                'paid_at' => $p->paid_at->toDateString(),
                'method' => $p->method,
                'notes' => $p->notes,
            ])->values()->toArray(),
        ];
    }

    public function recordPayment(array $data): DoctorPayment
    {
        return DoctorPayment::create([
            ...$data,
            'created_by' => auth()->id(),
        ]);
    }

    public function summarizeAll(?string $from, ?string $to): array
    {
        return Doctor::where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Doctor $doctor) => collect($this->calculateClaims($doctor->id, $from, $to))
                ->only(['doctor', 'total_claims', 'paid_amount', 'net_due'])
                ->toArray())
            ->values()
            ->toArray();
    }

    public function doctors()
    {
        return Doctor::where('is_active', true)->orderBy('name')->get(['id', 'name', 'fee_type', 'fee_value']);
    }
}
