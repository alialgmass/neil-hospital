<?php

namespace Tests\Feature\Doctor;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\BookingRevenueAccount;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Actions\PostDoctorDebtDeductionAction;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorDebtSettlement;
use Modules\Doctor\Models\DoctorPayment;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The server conversion: stored doctor debt (records, balances and the
 * doctor_debt:* entries booked at write-off) goes, and every payout already
 * made gets the deduction its period now computes.
 */
class ConvertDoctorDebtToComputedMigrationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'booking.pay', 'guard_name' => 'web']));
        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create(['name' => 'د. قديم', 'fee_type' => 'percentage', 'fee_value' => 100, 'is_active' => true]);
    }

    private function booking(float $price): Booking
    {
        $service = Service::create(['name' => 'كشف '.uniqid(), 'dept' => 'clinic', 'price' => $price, 'dev_treasury_fee' => 0]);

        return Booking::create([
            'file_no' => 'P-CV-'.uniqid(),
            'patient_name' => 'مريض',
            'dept' => 'clinic',
            'doctor_id' => $this->doctor->id,
            'visit_date' => '2026-11-10',
            'service_id' => $service->id,
            'service_name' => $service->name,
            'eye_side' => 'OD',
            'price' => $price,
            'discount' => 0,
            'ins_amount' => 0,
            'paid_amount' => 0,
            'pay_method' => 'cash',
            'pay_status' => 'unpaid',
            'status' => 'waiting',
        ]);
    }

    private function pay(Booking $booking, float $amount): void
    {
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => $amount, 'pay_method' => 'cash',
        ])->assertRedirect();
    }

    /** The old model's state: a debt record, a running balance and its write-off entry. */
    private function storedDebt(Booking $booking, float $amount): JournalEntry
    {
        DoctorDebtSettlement::create([
            'doctor_id' => $this->doctor->id, 'booking_id' => $booking->id, 'amount' => $amount, 'type' => 'incurred',
        ]);
        $this->doctor->update(['doctor_debt_balance' => $amount]);

        return app(JournalService::class)->record([
            'date' => '2026-11-10',
            'description' => 'مديونية طبيب قديمة',
            'debit_account_id' => app(SubledgerAccountResolver::class)->forDoctor($this->doctor->id),
            'credit_account_id' => app(BookingRevenueAccount::class)->idFor($booking),
            'amount' => $amount,
            'source' => JournalSource::DOCTOR_SHIFT,
            'reference' => $booking->file_no,
            'idempotency_key' => "doctor_debt:{$booking->file_no}:0:x:{$amount}",
        ]);
    }

    private function migrate(): void
    {
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_08_074609_convert_doctor_debt_to_computed.php');
        $migration->up();
    }

    private function liveDeductions(): float
    {
        return round((float) JournalEntry::where('idempotency_key', 'like', PostDoctorDebtDeductionAction::KEY_PREFIX.':%')
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->sum('amount'), 2);
    }

    public function test_it_clears_stored_debt_and_books_the_deduction_of_past_payouts(): void
    {
        $earned = $this->booking(1000);
        $this->pay($earned, 1000);
        $writtenOff = $this->booking(400);
        $this->pay($writtenOff, 0);
        $oldEntry = $this->storedDebt($writtenOff, 400);

        DoctorPayment::create([
            'doctor_id' => $this->doctor->id, 'amount' => 600, 'method' => 'cash',
            'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'paid_at' => '2026-12-01',
        ]);

        $this->migrate();

        $this->assertNotNull($oldEntry->fresh()->reversed_at);
        $this->assertDatabaseCount('doctor_debt_settlements', 0);
        $this->assertEquals(0, (float) $this->doctor->fresh()->doctor_debt_balance);
        $this->assertEquals(400.0, $this->liveDeductions());
    }

    public function test_running_it_twice_posts_nothing_more(): void
    {
        $earned = $this->booking(1000);
        $this->pay($earned, 1000);
        $writtenOff = $this->booking(400);
        $this->pay($writtenOff, 0);
        $this->storedDebt($writtenOff, 400);
        DoctorPayment::create([
            'doctor_id' => $this->doctor->id, 'amount' => 600, 'method' => 'cash',
            'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'paid_at' => '2026-12-01',
        ]);

        $this->migrate();
        $entries = JournalEntry::count();
        $this->migrate();

        $this->assertSame($entries, JournalEntry::count());
        $this->assertEquals(400.0, $this->liveDeductions());
    }

    public function test_debt_with_no_payout_is_only_cleared(): void
    {
        $writtenOff = $this->booking(400);
        $this->pay($writtenOff, 0);
        $this->storedDebt($writtenOff, 400);

        $this->migrate();

        $this->assertDatabaseCount('doctor_debt_settlements', 0);
        $this->assertEquals(0.0, $this->liveDeductions());
    }
}
