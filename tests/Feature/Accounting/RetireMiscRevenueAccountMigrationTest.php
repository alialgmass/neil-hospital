<?php

namespace Tests\Feature\Accounting;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\GuideChart;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\LedgerService;
use Modules\Booking\Models\Service;
use RuntimeException;
use Tests\TestCase;

/**
 * 4220 "إيرادات متنوعة" is removed together with the stock surpluses posted
 * to it by mistake.
 */
class RetireMiscRevenueAccountMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);
        $this->actingAs(User::factory()->create());

        Account::create([
            'id' => (string) Str::ulid(),
            'code' => '4220',
            'name' => 'إيرادات متنوعة',
            'group' => 'revenues',
            'nature' => 'credit',
            'parent_id' => Account::where('code', '4200')->value('id'),
            'balance' => 0,
            'is_active' => true,
            'is_postable' => true,
        ]);
    }

    private function postSurplus(float $amount, ?string $idempotencyKey): JournalEntry
    {
        return app(JournalService::class)->record([
            'date' => today()->toDateString(),
            'description' => 'زيادة جرد',
            'debit_account_id' => Account::where('code', '1051')->value('id'),
            'credit_account_id' => Account::where('code', '4220')->value('id'),
            'amount' => $amount,
            'source' => JournalSource::MANUAL,
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    private function balance(string $code): float
    {
        return (float) Account::where('code', $code)->value('balance');
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_20_070000_retire_misc_revenue_account_4220.php');
    }

    public function test_the_surpluses_and_the_account_are_deleted_and_can_be_restored(): void
    {
        $accountId = Account::where('code', '4220')->value('id');
        $stockTake = $this->postSurplus(40, 'stock_take:permit-1:item-1');
        $adjustment = $this->postSurplus(60, 'stock_adjustment:movement-1');
        $service = Service::create(['name' => 'كشف', 'dept' => 'clinic', 'price' => 100, 'revenue_account_id' => $accountId]);
        $reversed = $this->postSurplus(25, 'stock_adjustment:movement-2');
        app(JournalService::class)->reverse($reversed, JournalSource::REVERSAL, 'REV-1');
        $original = $stockTake->fresh()->getAttributes();

        $this->assertSame(100.0, $this->balance('4220'));
        $this->assertSame(100.0, $this->balance('1051'));

        $this->migration()->up();

        $this->assertSame(0, JournalEntry::count());
        $this->assertDatabaseMissing('accounts', ['code' => '4220']);
        $this->assertSame(0.0, $this->balance('1051'));
        $this->assertSame(0.0, $this->balance('5010'));
        $this->assertNull($service->fresh()->revenue_account_id);
        $this->assertNotContains('4220', collect(app(LedgerService::class)->trialBalance())->pluck('code')->all());

        $this->migration()->down();

        $this->assertSame(4, JournalEntry::count());
        $this->assertEquals($original, $stockTake->fresh()->getAttributes());
        $this->assertSame($accountId, $adjustment->fresh()->credit_account_id);
        $this->assertSame($accountId, $service->fresh()->revenue_account_id);
        $this->assertSame(100.0, $this->balance('4220'));
        $this->assertSame(100.0, $this->balance('1051'));
    }

    public function test_it_stops_before_any_change_when_the_account_holds_something_else(): void
    {
        $this->postSurplus(40, 'stock_take:permit-1:item-1');
        $this->postSurplus(60, null);

        try {
            $this->migration()->up();
            $this->fail('The migration should have stopped.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not stock surpluses', $e->getMessage());
        }

        $this->assertSame(2, JournalEntry::count());
        $this->assertSame(100.0, $this->balance('4220'));
    }

    public function test_the_seeder_no_longer_recreates_4220(): void
    {
        $this->assertArrayNotHasKey('4220', GuideChart::accounts());
        $this->assertArrayHasKey('4220', GuideChart::RETIRED);
        $this->assertNull(GuideChart::RETIRED['4220']);
    }
}
