<?php

namespace Tests\Feature\Accounting;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\InsuranceReceivableAccountResolver;
use Modules\Accounting\Services\JournalService;
use Modules\Insurance\Models\InsuranceCompany;
use Tests\TestCase;

/**
 * 1061 (a duplicate جلوب ميد receivable) and 4080 (pharmacy revenue, not in
 * the guide) hand their lines to 1035 and 4210 and are deactivated.
 */
class MergeRetiredAccountsMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);
        $this->actingAs(User::factory()->create());
    }

    private function makeAccount(string $code, string $name, string $parentCode, string $group, string $nature): Account
    {
        Account::where('code', $code)->delete();

        return Account::create([
            'id' => (string) Str::ulid(),
            'code' => $code,
            'name' => $name,
            'group' => $group,
            'nature' => $nature,
            'parent_id' => Account::where('code', $parentCode)->value('id'),
            'balance' => 0,
            'is_active' => true,
            'is_postable' => true,
        ]);
    }

    private function postEntry(string $debitCode, string $creditCode, float $amount): JournalEntry
    {
        return app(JournalService::class)->record([
            'date' => today()->toDateString(),
            'description' => 'test',
            'debit_account_id' => Account::where('code', $debitCode)->value('id'),
            'credit_account_id' => Account::where('code', $creditCode)->value('id'),
            'amount' => $amount,
            'source' => JournalSource::MANUAL,
        ]);
    }

    private function balance(string $code): float
    {
        return (float) Account::where('code', $code)->value('balance');
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_09_104719_merge_retired_accounts_1061_and_4080_into_guide_accounts.php');
    }

    public function test_the_duplicate_receivable_and_pharmacy_revenue_move_to_their_guide_accounts(): void
    {
        $this->makeAccount('1061', 'ذمم تأمين — جلوب ميد', '1030', 'assets', 'debit');
        $this->makeAccount('4080', 'إيرادات الأدوية والصيدلية', '4200', 'revenues', 'credit');

        $claim = $this->postEntry('1061', '4110', 900);
        $this->postEntry('1010', '1035', 900);
        $sale = $this->postEntry('1010', '4080', 120);

        $this->assertSame(900.0, $this->balance('1061'));
        $this->assertSame(-900.0, $this->balance('1035'));

        $this->migration()->up();

        $this->assertSame(Account::where('code', '1035')->value('id'), $claim->fresh()->debit_account_id);
        $this->assertSame(Account::where('code', '4210')->value('id'), $sale->fresh()->credit_account_id);
        $this->assertSame(0.0, $this->balance('1035'));
        $this->assertSame(0.0, $this->balance('1061'));
        $this->assertSame(120.0, $this->balance('4210'));
        $this->assertFalse((bool) Account::where('code', '1061')->value('is_active'));
        $this->assertFalse((bool) Account::where('code', '4080')->value('is_active'));

        $this->migration()->down();

        $this->assertSame(Account::where('code', '1061')->value('id'), $claim->fresh()->debit_account_id);
        $this->assertSame(900.0, $this->balance('1061'));
        $this->assertTrue((bool) Account::where('code', '1061')->value('is_active'));
    }

    public function test_a_1061_of_another_company_is_left_alone(): void
    {
        $this->makeAccount('1061', 'ذمم تأمين — شركة جديدة', '1030', 'assets', 'debit');
        $claim = $this->postEntry('1061', '4110', 500);

        $this->migration()->up();

        $this->assertSame(Account::where('code', '1061')->value('id'), $claim->fresh()->debit_account_id);
        $this->assertTrue((bool) Account::where('code', '1061')->value('is_active'));
    }

    public function test_a_1061_still_assigned_to_a_company_is_left_alone(): void
    {
        $duplicate = $this->makeAccount('1061', 'ذمم تأمين — جلوب ميد', '1030', 'assets', 'debit');
        InsuranceCompany::create(['name' => 'جلوب ميد', 'status' => 'active'])
            ->forceFill(['receivable_account_id' => $duplicate->id])->save();
        $claim = $this->postEntry('1061', '4110', 500);

        $this->migration()->up();

        $this->assertSame($duplicate->id, $claim->fresh()->debit_account_id);
    }

    public function test_a_retired_receivable_is_never_handed_to_a_company(): void
    {
        $retired = $this->makeAccount('1061', 'ذمم تأمين — شركة قديمة', '1030', 'assets', 'debit');
        $retired->update(['is_active' => false, 'is_postable' => false]);

        $company = InsuranceCompany::create(['name' => 'شركة قديمة', 'status' => 'active']);
        $accountId = app(InsuranceReceivableAccountResolver::class)->resolve($company->id);

        $this->assertNotSame($retired->id, $accountId);
        $this->assertSame('1062', DB::table('accounts')->where('id', $accountId)->value('code'));
    }
}
