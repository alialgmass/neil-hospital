<?php

namespace Tests\Feature\Surgery;

use App\Enums\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Actions\SyncDoctorDebtAction;
use Modules\Doctor\Services\DoctorClaimsService;
use Modules\Inventory\Enums\ItemCategory;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\SupplyBundle;
use Modules\Surgery\Models\Surgery;
use Tests\Feature\Booking\BookingLedgerHelpers;
use Tests\TestCase;

/**
 * The patient paid the whole price, but the supplies recorded on the case
 * cost more than that: what the payment does not cover is the doctor's debt.
 */
class SuppliesAbovePaymentDebtTest extends TestCase
{
    use BookingLedgerHelpers, RefreshDatabase;

    private InventoryItem $tube;

    private Booking $booking;

    private Surgery $surgery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookingLedger();

        $this->tube = InventoryItem::create([
            'name' => 'أنبوبة دمعية', 'code' => 'ITM-1', 'category' => ItemCategory::Medical, 'unit' => 'piece',
            'quantity' => 10, 'min_quantity' => 1, 'unit_cost' => 600, 'sell_price' => 900,
        ]);
        $room = SupplyBundle::create(['name' => 'فتح غرفه عمليات صغري', 'code' => 'B-1', 'price' => 450, 'is_active' => true]);

        $this->booking = $this->book($this->service(Department::Surgery, 1000));
        $this->surgery = Surgery::where('booking_id', $this->booking->id)->firstOrFail();

        // The bundle, then the full payment: 450 of 1,000 — nothing owed.
        $this->post("/surgery/{$this->surgery->id}/supplies", [
            'bundles' => [['bundle_id' => $room->id, 'qty' => 1, 'selected_items' => []]],
        ])->assertSessionHasNoErrors();
        $this->patch("/booking/{$this->booking->id}/pay", ['paid_amount' => 1000, 'pay_method' => 'cash'])
            ->assertSessionHasNoErrors();
        $this->assertDebt(0.0);
    }

    private function addTube(): void
    {
        $this->post("/surgery/{$this->surgery->id}/supplies", [
            'items' => [['inventory_item_id' => $this->tube->id, 'name' => $this->tube->name, 'qty' => 1, 'unit_cost' => 900]],
        ])->assertSessionHasNoErrors();
    }

    /** The statement and the ledger carry the same debt. */
    private function assertDebt(float $expected): void
    {
        $doctorId = $this->booking->doctor_id;
        $claims = app(DoctorClaimsService::class)->calculateClaims($doctorId, null, null);

        $this->assertEquals($expected, $claims['debt_deducted']);
        $this->assertEquals($expected, (float) JournalEntry::where('idempotency_key', 'like', SyncDoctorDebtAction::KEY_PREFIX.":{$this->booking->file_no}:%")
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->sum('amount'));
    }

    public function test_supplies_added_after_full_payment_put_the_excess_on_the_doctor(): void
    {
        $this->addTube();

        $this->assertDebt(350.0);
        $claims = app(DoctorClaimsService::class)->calculateClaims($this->booking->doctor_id, null, null);
        $this->assertEquals(0.0, $claims['rows'][0]['dr_share']);
        $this->assertEquals(350.0, $claims['rows'][0]['debt_incurred']);
        $this->assertEquals(-350.0, $claims['net_due']);

        // The stock's cost is booked at once too.
        $this->assertEquals(600.0, $this->balance('5010'));
    }

    public function test_completing_the_case_books_all_its_supplies_as_sold(): void
    {
        $this->addTube();

        foreach (['prep', 'in_progress', 'completed'] as $status) {
            $this->patch("/surgery/{$this->surgery->id}/status", ['status' => $status])->assertSessionHasNoErrors();
        }

        $this->assertDebt(350.0);
        // 1,000 covered by the payment + 350 on the doctor.
        $this->assertEquals(1350.0, abs($this->balance('4070')));
    }

    public function test_removing_the_supply_clears_the_debt(): void
    {
        $this->addTube();

        $this->delete("/surgery/{$this->surgery->id}/supplies/1", ['line_ref' => $this->tube->id])
            ->assertSessionHasNoErrors();

        $this->assertDebt(0.0);
    }

    public function test_cancelling_the_case_before_it_starts_clears_the_debt(): void
    {
        $this->addTube();

        $this->patch("/surgery/{$this->surgery->id}/status", ['status' => 'cancelled'])->assertSessionHasNoErrors();

        $this->assertDebt(0.0);
    }
}
