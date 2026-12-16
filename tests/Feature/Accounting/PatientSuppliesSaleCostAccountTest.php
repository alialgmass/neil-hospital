<?php

namespace Tests\Feature\Accounting;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\JournalService;
use Tests\TestCase;

/**
 * 5050 — تكلفة مستلزمات مباعة للمرضى: a postable cost account under 5000
 * that may relieve inventory, so the cost of a patient sale stays off 5010.
 */
class PatientSuppliesSaleCostAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);
        $this->actingAs(User::factory()->create());
    }

    private function postEntry(string $debitCode, string $creditCode, float $amount, JournalSource $source = JournalSource::MANUAL): JournalEntry
    {
        return app(JournalService::class)->record([
            'date' => today()->toDateString(),
            'description' => 'test',
            'debit_account_id' => Account::where('code', $debitCode)->value('id'),
            'credit_account_id' => Account::where('code', $creditCode)->value('id'),
            'amount' => $amount,
            'source' => $source,
        ]);
    }

    private function balance(string $code): float
    {
        return (float) Account::where('code', $code)->value('balance');
    }

    public function test_seeder_creates_5050_as_a_postable_cost_account_under_5000(): void
    {
        $account = Account::where('code', AccountCode::PATIENT_SUPPLIES_SALE_COST->value)->first();

        $this->assertNotNull($account);
        $this->assertSame('تكلفة مستلزمات مباعة للمرضى', $account->name);
        $this->assertSame('expenses', $account->group);
        $this->assertSame('debit', $account->nature);
        $this->assertTrue((bool) $account->is_postable);
        $this->assertTrue((bool) $account->is_active);
        $this->assertSame(Account::where('code', '5000')->value('id'), $account->parent_id);
    }

    public function test_migration_adds_5050_to_a_live_chart_that_lacks_it_and_is_idempotent(): void
    {
        Account::where('code', '5050')->delete();
        $migration = require database_path('migrations/2026_12_13_120000_add_patient_supplies_sale_cost_account.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, Account::where('code', '5050')->count());
        $this->assertSame(Account::where('code', '5000')->value('id'), Account::where('code', '5050')->value('parent_id'));
    }

    public function test_migration_down_keeps_5050_once_it_has_postings(): void
    {
        $this->postEntry('5050', '5010', 3000);
        $migration = require database_path('migrations/2026_12_13_120000_add_patient_supplies_sale_cost_account.php');

        $migration->down();

        $this->assertTrue(Account::where('code', '5050')->exists());
    }

    public function test_sale_cost_may_relieve_inventory_through_5050(): void
    {
        $this->postEntry(AccountCode::INVENTORY->value, AccountCode::CASH->value, 2500);

        $entry = $this->postEntry('5050', AccountCode::INVENTORY->value, 2500);

        $this->assertNotNull($entry->id);
        $this->assertContains('5050', AccountCode::costOfServiceCodes());
    }

    public function test_reclassification_from_5010_to_5050_is_allowed(): void
    {
        $entry = $this->postEntry('5050', '5010', 3000);

        $this->assertNotNull($entry->id);
    }

    public function test_history_migration_moves_old_item_sale_cost_to_5050_and_down_restores_it(): void
    {
        $this->postEntry(AccountCode::INVENTORY->value, AccountCode::CASH->value, 10000);
        $saleCost = $this->postEntry('5010', AccountCode::INVENTORY->value, 3000, JournalSource::ITEM_SALE);
        $issue = $this->postEntry('5010', AccountCode::INVENTORY->value, 2783.20, JournalSource::SUPPLIES_USED);
        $saleRevenue = $this->postEntry(AccountCode::CASH->value, '4210', 4100, JournalSource::ITEM_SALE);
        $reversedSale = $this->postEntry('5030', AccountCode::INVENTORY->value, 500, JournalSource::ITEM_SALE);
        $reversal = app(JournalService::class)->reverse($reversedSale, JournalSource::REVERSAL, 'REV-1');

        $migration = require database_path('migrations/2026_12_13_120100_move_item_sale_cost_history_to_5050.php');
        $migration->up();

        $saleCostId = Account::where('code', '5050')->value('id');
        $this->assertSame($saleCostId, $saleCost->fresh()->debit_account_id);
        $this->assertSame($saleCostId, $reversedSale->fresh()->debit_account_id);
        $this->assertSame($saleCostId, $reversal->fresh()->credit_account_id);
        $this->assertSame(Account::where('code', '5010')->value('id'), $issue->fresh()->debit_account_id);
        $this->assertSame(Account::where('code', '1010')->value('id'), $saleRevenue->fresh()->debit_account_id);
        $this->assertSame(3000.0, $this->balance('5050'));
        $this->assertSame(2783.2, $this->balance('5010'));
        $this->assertSame(0.0, $this->balance('5030'));

        $migration->down();

        $this->assertSame(Account::where('code', '5010')->value('id'), $saleCost->fresh()->debit_account_id);
        $this->assertSame(0.0, $this->balance('5050'));
        $this->assertSame(5783.2, $this->balance('5010'));
    }
}
