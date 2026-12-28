<?php

namespace Tests\Feature\Booking;

use App\Enums\Department;
use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\InsuranceCompany;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorClaimsService;
use Modules\Surgery\Models\OrBed;
use Modules\Surgery\Models\OrRoom;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** Drives bookings through the real screens and reads the ledger back. */
trait BookingLedgerHelpers
{
    private Doctor $doctor;

    private Doctor $delegate;

    private InsuranceCompany $company;

    private function setUpBookingLedger(): void
    {
        $this->travelTo('2026-12-27 10:00');
        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        foreach (['booking.create', 'booking.edit', 'booking.edit_prices', 'booking.edit_completed', 'booking.pay', 'booking.delete', 'surgery.write', 'accounting.write', 'drpayments.write', 'drpayments.view'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        $this->actingAs(User::factory()->create()->assignRole($role));

        $this->doctor = Doctor::create(['name' => 'د. أحمد', 'fee_type' => 'percentage', 'fee_value' => 50, 'is_active' => true]);
        $this->delegate = Doctor::create(['name' => 'د. تخدير', 'fee_type' => 'fixed', 'fee_value' => 0, 'is_active' => true]);
        $this->company = InsuranceCompany::create(['name' => 'شركة التأمين', 'coverage_pct' => 80]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function service(Department $dept, float $price, array $overrides = []): Service
    {
        return Service::create([
            'name' => "خدمة {$dept->value}", 'dept' => $dept->value, 'price' => $price, 'ins_price' => $price,
            'one_eye_price' => $price, 'status' => 'active', ...$overrides,
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function book(Service $service, array $overrides = []): Booking
    {
        $payload = $this->payload($service, $overrides);

        if (in_array($payload['dept'], [Department::Surgery->value, Department::Lasik->value], true)) {
            $room = OrRoom::create(['name' => 'غرفة '.(OrRoom::count() + 1)]);
            $payload['bed_id'] = OrBed::create(['room_id' => $room->id, 'bed_number' => 1])->id;
        }

        $this->post('/booking', $payload)->assertSessionHasNoErrors();

        return Booking::latest('id')->firstOrFail();
    }

    /** @param  array<string, mixed>  $overrides */
    private function bookInsurance(Service $service, float $insuranceShare, float $doctorFee, array $overrides = []): Booking
    {
        $this->doctor->services()->syncWithoutDetaching([$service->id => ['fee' => $doctorFee]]);

        return $this->book($service, [
            'pay_method' => 'insurance', 'ins_company_id' => $this->company->id, 'ins_amount' => $insuranceShare, ...$overrides,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Service $service, array $overrides = []): array
    {
        return [
            'patient_name' => 'مريض', 'dept' => $service->dept instanceof Department ? $service->dept->value : $service->dept,
            'eye_side' => 'OD', 'visit_date' => '2026-12-27', 'service_id' => $service->id, 'service_name' => $service->name,
            'doctor_id' => $this->doctor->id, 'price' => (float) $service->price, 'discount' => 0, 'ins_amount' => 0,
            'paid_amount' => 0, 'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
            ...$overrides,
        ];
    }

    /** The edit form as the screen sends it: every current value, plus the change. */
    private function editPayload(Booking $booking, array $changes): array
    {
        $booking = $booking->fresh();

        return $this->payload($booking->service, [
            'price' => (float) $booking->price, 'discount' => (float) $booking->discount, 'ins_amount' => (float) $booking->ins_amount,
            'paid_amount' => (float) $booking->paid_amount, 'pay_method' => $booking->pay_method->value,
            'pay_status' => $booking->pay_status->value, 'status' => (string) $booking->status,
            'ins_company_id' => $booking->ins_company_id, ...$changes,
        ]);
    }

    /** @param  array<string, mixed>  $changes */
    private function edit(Booking $booking, array $changes): void
    {
        $this->put("/booking/{$booking->id}", $this->editPayload($booking, $changes))->assertSessionHasNoErrors();
    }

    private function pay(Booking $booking, float $amount, string $method = 'cash'): void
    {
        $this->patch("/booking/{$booking->id}/pay", ['paid_amount' => $amount, 'pay_method' => $method])->assertSessionHasNoErrors();
    }

    private function moveTo(Booking $booking, string ...$statuses): void
    {
        foreach ($statuses as $status) {
            $this->patch("/booking/{$booking->id}/status", ['status' => $status, 'cancel_reason' => 'سبب'])->assertSessionHasNoErrors();
        }
    }

    private function complete(Booking $booking): void
    {
        $this->moveTo($booking, 'confirmed', 'in_progress', 'completed');
    }

    private function delegateTo(Booking $booking, float $amount): void
    {
        $this->post('/surgery', [
            'booking_id' => $booking->id, 'dept' => 'surgery', 'surgeon_id' => $this->doctor->id,
            'delegations' => [['doctor_id' => $this->delegate->id, 'role' => 'anesthesia', 'service_name' => 'تخدير', 'amount' => $amount]],
        ])->assertSessionHasNoErrors();
    }

    /** Debit minus credit over every entry, reversals included. */
    private function balance(string $accountCode): float
    {
        return $this->accountBalance((string) Account::where('code', $accountCode)->value('id'));
    }

    private function accountBalance(string $accountId): float
    {
        return round((float) JournalEntry::where('debit_account_id', $accountId)->sum('amount')
            - (float) JournalEntry::where('credit_account_id', $accountId)->sum('amount'), 2);
    }

    /** What the ledger owes the doctor. */
    private function ledgerDues(Doctor $doctor): float
    {
        $accountId = $doctor->fresh()->payable_account_id;

        return $accountId === null ? 0.0 : 0.0 - $this->accountBalance($accountId);
    }

    /** What the claims screen says the doctor is owed. */
    private function screenDues(Doctor $doctor): float
    {
        return (float) app(DoctorClaimsService::class)->calculateClaims($doctor->id, null, null)['net_due'];
    }

    private function assertDues(float $expected, Doctor $doctor): void
    {
        $this->assertEquals($expected, $this->ledgerDues($doctor), 'ledger');
        $this->assertEquals($expected, $this->screenDues($doctor), 'claims screen');
    }

    private function receivable(): float
    {
        return round((float) JournalEntry::where('idempotency_key', 'like', 'insurance_claim_submit:%')->whereNull('reversed_at')->sum('amount'), 2);
    }
}
