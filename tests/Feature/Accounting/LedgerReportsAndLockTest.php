<?php

namespace Tests\Feature\Accounting;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\BalanceSheetService;
use Modules\Accounting\Services\IncomeStatementService;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\LedgerService;
use Modules\Accounting\Services\MonthlySettlementService;
use Modules\Admin\Enums\SystemModule;
use Modules\Admin\Models\Setting;
use Tests\TestCase;

/** The reports agree with the journal, and a closed month stays closed. */
class LedgerReportsAndLockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-25');
        $this->seed(AccountsSeeder::class);
        $this->actingAs(User::factory()->create());
    }

    private function accountId(string $code): string
    {
        return Account::where('code', $code)->firstOrFail()->id;
    }

    private function postEntry(string $debit, string $credit, float $amount, string $date = '2026-12-05', JournalSource $source = JournalSource::MANUAL): JournalEntry
    {
        return app(JournalService::class)->record([
            'date' => $date,
            'description' => 'قيد',
            'debit_account_id' => $this->accountId($debit),
            'credit_account_id' => $this->accountId($credit),
            'amount' => $amount,
            'source' => $source,
        ]);
    }

    public function test_contra_revenue_is_taken_off_revenue(): void
    {
        $this->postEntry('1010', '4010', 1000);
        $this->postEntry('4910', '1010', 100);

        $this->assertEquals(900.0, app(IncomeStatementService::class)->get()['totalRevenue']);
    }

    public function test_account_statement_starts_from_the_opening_balance(): void
    {
        $this->postEntry('1010', '4010', 1000, '2026-11-05');
        $this->postEntry('1010', '4010', 200);

        $statement = app(LedgerService::class)->accountStatement($this->accountId('1010'), '2026-12-01', null);

        $this->assertEquals(1000.0, $statement['opening_balance']);
        $this->assertEquals(1200.0, $statement['statement'][0]['balance']);
    }

    public function test_settlement_preview_is_net_of_reversals(): void
    {
        $entry = $this->postEntry('1010', '4010', 1000);
        app(JournalService::class)->reverse($entry, JournalSource::REVERSAL, 'REV-1', null, '2026-12-06');

        $this->assertEquals(0.0, app(MonthlySettlementService::class)->preview('2026-12')['total_revenue']);
    }

    public function test_accounts_of_a_module_switched_off_still_count_when_they_carry_a_balance(): void
    {
        $this->postEntry('1010', '4040', 1000);
        Setting::updateOrCreate(['key' => SystemModule::Lasik->settingKey()], ['value' => 'false']);
        Cache::flush();

        $this->assertFalse(SystemModule::Lasik->isEnabled());
        $this->assertTrue(app(BalanceSheetService::class)->get()['isBalanced']);
        $this->assertEquals(1000.0, app(IncomeStatementService::class)->get()['totalRevenue']);
    }

    public function test_a_manual_entry_in_a_closed_month_is_refused(): void
    {
        app(MonthlySettlementService::class)->lock('2026-11');
        $entries = JournalEntry::count();

        try {
            $this->postEntry('1010', '4010', 50, '2026-11-10');
            $this->fail('The entry should have been refused.');
        } catch (ValidationException) {
            $this->assertSame($entries, JournalEntry::count());
        }
    }

    public function test_a_system_entry_dated_in_a_closed_month_goes_to_the_open_one(): void
    {
        app(MonthlySettlementService::class)->lock('2026-11');

        $entry = $this->postEntry('1010', '4010', 50, '2026-11-10', JournalSource::AUTO_BOOKING);

        $this->assertSame('2026-12', $entry->fresh()->date->format('Y-m'));
    }

    public function test_a_reversal_of_a_closed_month_entry_goes_to_the_open_one(): void
    {
        $entry = $this->postEntry('1010', '4010', 50, '2026-11-10');
        app(MonthlySettlementService::class)->lock('2026-11');

        app(JournalService::class)->reverse($entry, JournalSource::REVERSAL, 'REV-1', null, '2026-11-10');

        $reversal = JournalEntry::where('reversal_of_id', $entry->id)->sole();
        $this->assertSame('2026-12', $reversal->date->format('Y-m'));
    }
}
