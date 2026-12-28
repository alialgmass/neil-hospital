<?php

namespace Tests\Feature\Surgery;

use App\Enums\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Booking\Models\Booking;
use Modules\Inventory\Enums\ItemCategory;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\StockPermit;
use Modules\Inventory\Models\SupplyBundle;
use Modules\Surgery\Models\Surgery;
use Tests\Feature\Booking\BookingLedgerHelpers;
use Tests\TestCase;

class CancelledCaseSuppliesTest extends TestCase
{
    use BookingLedgerHelpers, RefreshDatabase;

    private InventoryItem $gloves;

    private SupplyBundle $bundle;

    private Booking $booking;

    private Surgery $surgery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookingLedger();

        $this->gloves = InventoryItem::create([
            'name' => 'قفازات', 'code' => 'ITM-1', 'category' => ItemCategory::Medical, 'unit' => 'piece',
            'quantity' => 100, 'min_quantity' => 1, 'unit_cost' => 10, 'sell_price' => 15,
        ]);
        $this->bundle = SupplyBundle::create(['name' => 'بند مياه بيضاء', 'code' => 'B-1', 'price' => 200, 'is_active' => true]);
        $this->bundle->items()->create(['inventory_item_id' => $this->gloves->id, 'item_name' => 'قفازات', 'qty' => 2, 'unit_cost' => 10]);

        $this->booking = $this->book($this->service(Department::Surgery, 5000));
        $this->surgery = Surgery::where('booking_id', $this->booking->id)->firstOrFail();
    }

    /** 5 gloves on their own and a bundle holding 2 more. */
    private function recordSupplies(): void
    {
        $this->post("/surgery/{$this->surgery->id}/supplies", [
            'items' => [['inventory_item_id' => $this->gloves->id, 'name' => 'قفازات', 'qty' => 5, 'unit_cost' => 15]],
            'bundles' => [['bundle_id' => $this->bundle->id, 'qty' => 1]],
        ])->assertSessionHasNoErrors();
    }

    public function test_cancelling_before_the_start_returns_the_supplies_and_their_cost(): void
    {
        $this->recordSupplies();
        $this->assertEquals(93.0, (float) $this->gloves->fresh()->quantity);
        $this->assertEquals(70.0, $this->balance('5010'));

        $this->moveTo($this->booking, 'cancelled');

        $this->assertEquals(100.0, (float) $this->gloves->fresh()->quantity);
        $this->assertEquals(0.0, $this->balance('5010'));
        $this->assertEquals(0.0, $this->balance('1051'));
        $this->assertSame([], $this->surgery->fresh()->supplies_used);
        $this->assertEquals(0.0, (float) $this->surgery->fresh()->supply_total);
        $this->assertSame(0, StockPermit::count());
        $this->assertEquals(0.0, (float) StockMovement::where('item_id', $this->gloves->id)->sum('qty'));
    }

    public function test_cancelling_once_under_way_keeps_the_supplies_consumed(): void
    {
        $this->recordSupplies();

        foreach (['prep', 'in_progress', 'cancelled'] as $status) {
            $this->patch("/surgery/{$this->surgery->id}/status", ['status' => $status])->assertSessionHasNoErrors();
        }

        $this->assertEquals(93.0, (float) $this->gloves->fresh()->quantity);
        $this->assertEquals(70.0, $this->balance('5010'));
    }

    public function test_issuing_a_bundle_is_logged_in_the_stores_movements(): void
    {
        $this->post("/surgery/{$this->surgery->id}/supplies", ['bundles' => [['bundle_id' => $this->bundle->id, 'qty' => 1]]])
            ->assertSessionHasNoErrors();

        $movement = StockMovement::sole();
        $this->assertSame(StockMovementType::Issue, $movement->type);
        $this->assertEquals(-2.0, (float) $movement->qty);
        $this->assertSame($this->booking->file_no, $movement->file_no);
    }

    public function test_a_bundle_cannot_take_more_than_the_store_holds(): void
    {
        $this->gloves->update(['quantity' => 1]);

        $this->post("/surgery/{$this->surgery->id}/supplies", ['bundles' => [['bundle_id' => $this->bundle->id, 'qty' => 1]]])
            ->assertSessionHasErrors('items');

        $this->assertEquals(1.0, (float) $this->gloves->fresh()->quantity);
        $this->assertSame(0, StockPermit::count());
        $this->assertEquals(0.0, $this->balance('5010'));
    }
}
