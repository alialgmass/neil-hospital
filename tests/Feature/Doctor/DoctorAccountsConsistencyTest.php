<?php

namespace Tests\Feature\Doctor;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Enums\Subledger;
use Modules\Accounting\Exceptions\AccountingException;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Accounting\Services\TreasuryService;
use Modules\Admin\Actions\UpdateServiceAction;
use Modules\Admin\Models\Setting;
use Modules\Booking\Actions\CancelBookingAction;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Actions\RecordDoctorPaymentAction;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorLedgerAuditService;
use Modules\Doctor\Services\DoctorShareLookup;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The doctor-claims screen, the doctor's payable account and the treasury
 * must move together, whatever screen changes a booking or pays a doctor.
 */
class DoctorAccountsConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        foreach (['booking.create', 'booking.pay'] as $name) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }

        $this->user = User::factory()->create();
        $this->user->assignRole($role);
        $this->actingAs($this->user);

        $this->doctor = Doctor::create(['name' => 'د. أحمد', 'fee_type' => 'percentage', 'fee_value' => 50]);
    }

    private function paidBooking(float $price = 500, array $overrides = []): Booking
    {
        $this->post('/booking', array_merge([
            'patient_name' => 'محمد علي', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => today()->toDateString(),
            'doctor_id' => $this->doctor->id, 'price' => $price, 'discount' => 0, 'ins_amount' => 0,
            'paid_amount' => 0, 'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
        ], $overrides))->assertSessionHasNoErrors();

        $booking = Booking::latest('created_at')->firstOrFail();
        $this->patch("/booking/{$booking->id}/pay", ['paid_amount' => $price, 'pay_method' => 'cash'])->assertRedirect();

        return $booking->fresh();
    }

    private function liveDues(Booking $booking): float
    {
        $accountId = $this->doctor->fresh()->payable_account_id;

        return round(
            (float) JournalEntry::where('credit_account_id', $accountId)->sum('amount')
            - (float) JournalEntry::where('debit_account_id', $accountId)->sum('amount'),
            2,
        );
    }

    private function audit(): array
    {
        return app(DoctorLedgerAuditService::class)->audit($this->doctor->fresh(), null, null);
    }

    public function test_the_audit_finds_no_gap_when_the_screen_and_the_ledger_agree(): void
    {
        $this->paidBooking();

        $report = $this->audit();

        $this->assertEquals(250, $report['screen_dues']);
        $this->assertEquals(250, $report['ledger_dues']);
        $this->assertEquals(0, $report['dues_gap']);
        $this->assertSame([], $report['booking_gaps']);

        $this->artisan('accounting:audit-doctors', ['--alert' => true])->assertSuccessful();
    }

    public function test_the_audit_names_the_booking_behind_a_gap_and_alerts(): void
    {
        $booking = $this->paidBooking();
        // Edited the old way: the row changes, the ledger does not.
        Booking::withoutEvents(fn () => $booking->update(['price' => 800, 'paid_amount' => 800]));

        $report = $this->audit();

        $this->assertEquals(-150, $report['dues_gap']);
        $this->assertSame($booking->file_no, $report['booking_gaps'][0]['file_no']);

        $this->artisan('accounting:audit-doctors', ['--alert' => true])
            ->expectsOutputToContain($this->doctor->name)
            ->assertFailed();
    }

    public function test_an_unpaid_case_is_not_counted_as_a_gap(): void
    {
        $this->post('/booking', [
            'patient_name' => 'محمد', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => today()->toDateString(),
            'doctor_id' => $this->doctor->id, 'price' => 500, 'discount' => 0, 'ins_amount' => 0,
            'paid_amount' => 0, 'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
        ])->assertSessionHasNoErrors();

        $report = $this->audit();

        $this->assertEquals(250, $report['not_yet_posted']);
        $this->assertEquals(0, $report['dues_gap']);
    }

    public function test_the_audit_lists_duplicate_payouts_and_payouts_outside_doctor_payments(): void
    {
        $this->paidBooking(1000);
        $payment = ['doctor_id' => $this->doctor->id, 'amount' => 100, 'paid_at' => today()->toDateString(), 'method' => 'cash'];
        app(RecordDoctorPaymentAction::class)->execute($payment);
        app(RecordDoctorPaymentAction::class)->execute($payment);

        // A payout straight on the doctor's account, the way 2211 was paid.
        app(JournalService::class)->record([
            'date' => today()->toDateString(), 'description' => 'صرف لطبيب',
            'debit_account_id' => $this->doctor->fresh()->payable_account_id,
            'credit_account_id' => Account::where('code', '1010')->value('id'),
            'amount' => 70, 'source' => JournalSource::SETTLEMENT,
        ]);

        $report = $this->audit();

        $this->assertCount(1, $report['duplicate_payments']);
        $this->assertCount(2, $report['duplicate_payments'][0]['payment_ids']);
        $this->assertCount(1, $report['payouts_outside_payments']);
        $this->assertEquals(70, $report['payouts_outside_payments'][0]['amount']);
        $this->assertEquals(70, $report['paid_gap']);
    }

    public function test_a_booking_edited_from_any_screen_re_posts_its_dues(): void
    {
        $this->withoutDefer();
        $booking = $this->paidBooking();

        // The operations screen / the assistant change the row directly.
        $booking->update(['price' => 800, 'paid_amount' => 800]);

        $this->assertEquals(400, $this->liveDues($booking));
        $this->assertEquals(0, $this->audit()['dues_gap']);
    }

    public function test_cancelling_a_paid_booking_reverses_its_dues_without_bringing_back_old_ones(): void
    {
        $this->withoutDefer();
        $booking = $this->paidBooking();
        $booking->update(['price' => 800, 'paid_amount' => 800]);

        app(CancelBookingAction::class)->execute($booking->id, 'خطأ', adminOverride: true);

        $this->assertEquals(0, $this->liveDues($booking));
        $this->assertEquals(0, $this->audit()['dues_gap']);
    }

    public function test_the_resync_undoes_dues_put_back_by_an_old_cancellation(): void
    {
        $this->withoutDefer();
        $booking = $this->paidBooking();
        $booking->update(['price' => 800, 'paid_amount' => 800]);
        Booking::withoutEvents(fn () => $booking->update(['status' => 'cancelled']));

        // The old cancellation also reversed the edit's own reversal.
        $journal = app(JournalService::class);
        JournalEntry::where('reference', $booking->file_no)->whereNull('reversed_at')->get()
            ->each(fn (JournalEntry $entry) => $journal->reverse($entry, JournalSource::REVERSAL, 'REV-'.$booking->file_no, 'عكس قيد — إلغاء حجز'));
        $this->assertEquals(250, $this->liveDues($booking));

        $this->artisan('bookings:resync-accounting', ['--dry-run' => true])->assertSuccessful();
        $this->assertEquals(250, $this->liveDues($booking));

        $this->artisan('bookings:resync-accounting')->assertSuccessful();

        $this->assertEquals(0, $this->liveDues($booking));
    }

    public function test_a_manual_journal_entry_on_a_doctors_account_is_refused(): void
    {
        $this->expectException(AccountingException::class);

        app(JournalService::class)->record([
            'date' => today()->toDateString(), 'description' => 'قيد يدوي',
            'debit_account_id' => app(SubledgerAccountResolver::class)->forDoctor($this->doctor->id),
            'credit_account_id' => Account::where('code', '1010')->value('id'),
            'amount' => 100, 'source' => JournalSource::MANUAL,
        ]);
    }

    public function test_a_voucher_on_a_doctor_account_no_doctor_is_linked_to_is_refused(): void
    {
        app(SubledgerAccountResolver::class)->forDoctor($this->doctor->id);
        $orphanId = $this->doctorAccount('2298', 'دائنون — د. أحمد محمد');

        try {
            app(TreasuryService::class)->recordManual([
                'type' => 'out', 'description' => 'صرف', 'amount' => 100,
                'date' => today()->toDateString(), 'account_id' => $orphanId,
            ]);
            $this->fail('The voucher was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('account_id', $e->errors());
        }

        $this->assertSame(0, JournalEntry::where('debit_account_id', $orphanId)->count());
    }

    public function test_a_duplicate_doctor_account_is_merged_into_the_doctors_own(): void
    {
        $ownId = app(SubledgerAccountResolver::class)->forDoctor($this->doctor->id);
        $duplicateId = $this->doctorAccount('2298', 'دائنون — د. أحمد محمد');
        app(JournalService::class)->record([
            'date' => today()->toDateString(), 'description' => 'صرف قديم',
            'debit_account_id' => $duplicateId, 'credit_account_id' => Account::where('code', '1010')->value('id'),
            'amount' => 300, 'source' => JournalSource::SETTLEMENT,
        ]);
        $ownCode = Account::find($ownId)->code;

        $this->artisan('accounting:merge-doctor-account', ['from' => '2298', 'into' => $ownCode])->assertSuccessful();
        $this->assertTrue((bool) Account::find($duplicateId)->is_active);

        $this->artisan('accounting:merge-doctor-account', ['from' => '2298', 'into' => $ownCode, '--apply' => true])->assertSuccessful();

        $this->assertFalse((bool) Account::find($duplicateId)->is_active);
        $balance = fn (string $id) => (float) JournalEntry::where('credit_account_id', $id)->sum('amount') - (float) JournalEntry::where('debit_account_id', $id)->sum('amount');
        $this->assertEquals(0, $balance($duplicateId));
        $this->assertEquals(-300, $balance($ownId));
    }

    public function test_a_doctor_gets_the_guide_account_carrying_a_longer_form_of_their_name(): void
    {
        $guideId = $this->doctorAccount('2297', 'دائنون — دكتور زكريا عبد الفتاح فهمي');
        $doctor = Doctor::create(['name' => 'دكتور زكريا عبدالفتاح', 'fee_type' => 'percentage', 'fee_value' => 50]);

        $this->assertSame($guideId, app(SubledgerAccountResolver::class)->forDoctor($doctor->id));
    }

    public function test_changing_a_services_fees_re_posts_its_unsettled_cases(): void
    {
        $service = Service::create(['name' => 'كشف', 'dept' => 'clinic', 'price' => 500, 'center_type' => 'fixed', 'center_val' => 100]);
        $booking = $this->paidBooking(500, ['service_id' => $service->id, 'service_name' => $service->name]);
        $before = $this->liveDues($booking);

        app(UpdateServiceAction::class)->execute($service, ['dev_treasury_fee' => 100]);

        $this->assertEquals(250, $before);
        $this->assertEquals(200, $this->liveDues($booking));
        $this->assertEquals(0, $this->audit()['dues_gap']);
    }

    public function test_fix_insurance_fee_previews_then_saves_the_default_fee(): void
    {
        $this->assertNull(DoctorShareLookup::insuranceDefaultFee());

        $this->artisan('accounting:audit-doctors', ['--fix-insurance-fee' => 750])->assertSuccessful();
        $this->assertNull(DoctorShareLookup::insuranceDefaultFee());

        $this->artisan('accounting:audit-doctors', ['--fix-insurance-fee' => 750, '--apply' => true])->assertSuccessful();
        $this->assertSame(750.0, DoctorShareLookup::insuranceDefaultFee());
        $this->assertSame('750', (string) Setting::getValue(DoctorShareLookup::INSURANCE_DEFAULT_FEE_SETTING));
    }

    private function doctorAccount(string $code, string $name): string
    {
        $id = (string) Str::ulid();

        DB::table('accounts')->insert([
            'id' => $id, 'code' => $code, 'name' => $name, 'group' => 'liabilities', 'nature' => 'credit',
            'parent_id' => Account::where('code', Subledger::Doctor->masterCode()->value)->value('id'),
            'balance' => 0, 'is_active' => true, 'is_postable' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}
