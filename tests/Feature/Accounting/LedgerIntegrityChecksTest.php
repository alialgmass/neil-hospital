<?php

namespace Tests\Feature\Accounting;

use App\Models\User;
use App\Services\AlertService;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\GuideConformanceService;
use Modules\Accounting\Services\InsuranceReceivableAccountResolver;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Doctor\Actions\RecordDoctorPaymentAction;
use Modules\Doctor\Actions\SyncDoctorDebtAction;
use Modules\Doctor\Models\Doctor;
use Modules\Insurance\Models\InsuranceCompany;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\ItemSalesInvoice;
use Tests\TestCase;

/**
 * The daily integrity checks: a doctor paid above his dues, an item sale
 * with no revenue entry, and stock on hand against the inventory accounts.
 */
class LedgerIntegrityChecksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);
        $this->actingAs(User::factory()->create());
    }

    /**
     * @return array<string, array{label: string, passed: bool, details: array<int, string>}>
     */
    private function checks(): array
    {
        return app(GuideConformanceService::class)->run();
    }

    public function test_a_clean_ledger_passes_both_checks(): void
    {
        $this->assertTrue($this->checks()['doctor_overpaid']['passed']);
        $this->assertTrue($this->checks()['item_sales']['passed']);
    }

    public function test_a_doctor_paid_with_nothing_due_is_flagged(): void
    {
        $doctor = Doctor::create(['name' => 'د. البحار', 'fee_type' => 'percentage', 'fee_value' => 10, 'is_active' => true]);

        app(RecordDoctorPaymentAction::class)->execute([
            'doctor_id' => $doctor->id, 'amount' => 900, 'method' => 'cash', 'paid_at' => today()->toDateString(),
        ]);

        $check = $this->checks()['doctor_overpaid'];

        $this->assertFalse($check['passed']);
        $this->assertStringContainsString('900.00', $check['details'][0]);
    }

    public function test_a_doctors_case_debt_is_not_reported_as_an_overpayment(): void
    {
        $doctor = Doctor::create(['name' => 'د. مدين', 'fee_type' => 'percentage', 'fee_value' => 50, 'is_active' => true]);
        $this->postCaseDebt($doctor, 450);

        $this->assertTrue($this->checks()['doctor_overpaid']['passed']);

        app(RecordDoctorPaymentAction::class)->execute([
            'doctor_id' => $doctor->id, 'amount' => 100, 'method' => 'cash', 'paid_at' => today()->toDateString(),
        ]);

        $check = $this->checks()['doctor_overpaid'];
        $this->assertFalse($check['passed']);
        $this->assertStringContainsString('100.00', $check['details'][0]);
    }

    public function test_a_reversed_case_debt_no_longer_explains_a_debit_balance(): void
    {
        $doctor = Doctor::create(['name' => 'د. مدين', 'fee_type' => 'percentage', 'fee_value' => 50, 'is_active' => true]);
        $debt = $this->postCaseDebt($doctor, 450);
        app(JournalService::class)->reverse($debt, JournalSource::REVERSAL, 'P-1', 'عكس مديونية', today()->toDateString());
        app(RecordDoctorPaymentAction::class)->execute([
            'doctor_id' => $doctor->id, 'amount' => 100, 'method' => 'cash', 'paid_at' => today()->toDateString(),
        ]);

        $this->assertStringContainsString('100.00', $this->checks()['doctor_overpaid']['details'][0]);
    }

    private function postCaseDebt(Doctor $doctor, float $amount): JournalEntry
    {
        $payable = app(SubledgerAccountResolver::class)->forDoctor($doctor->id);

        return app(JournalService::class)->record([
            'date' => today()->toDateString(), 'description' => 'مديونية حالة', 'amount' => $amount,
            'debit_account_id' => $payable, 'credit_account_id' => Account::where('code', '4010')->value('id'),
            'source' => JournalSource::DOCTOR_PAYMENT, 'reference' => 'P-1',
            'idempotency_key' => SyncDoctorDebtAction::KEY_PREFIX.':P-1:1:x:450',
        ]);
    }

    public function test_an_item_sale_without_its_revenue_entry_is_flagged(): void
    {
        ItemSalesInvoice::create([
            'invoice_no' => 'SAL-2026-00001', 'invoice_date' => today()->toDateString(), 'customer_name' => 'محمد',
            'pay_method' => 'cash', 'subtotal' => 8175, 'discount' => 0, 'total' => 8175, 'cost_total' => 1489.46,
        ]);

        $check = $this->checks()['item_sales'];

        $this->assertFalse($check['passed']);
        $this->assertStringContainsString('SAL-2026-00001', $check['details'][0]);
    }

    public function test_stock_on_hand_is_compared_with_the_inventory_accounts(): void
    {
        InventoryItem::create([
            'name' => 'قطرة', 'code' => 'ITM-1', 'category' => 'medical', 'unit' => 'piece',
            'quantity' => 10, 'min_quantity' => 0, 'unit_cost' => 20, 'sell_price' => 30,
        ]);

        $stock = app(GuideConformanceService::class)->stockValueReconciliation();

        $this->assertSame(200.0, $stock['stock_value']);
        $this->assertSame(0.0, $stock['ledger_balance']);
        $this->assertSame(200.0, $stock['difference']);
    }

    public function test_the_daily_run_raises_an_alert_until_a_run_passes(): void
    {
        $doctor = Doctor::create(['name' => 'د. البحار', 'fee_type' => 'percentage', 'fee_value' => 10, 'is_active' => true]);
        app(RecordDoctorPaymentAction::class)->execute([
            'doctor_id' => $doctor->id, 'amount' => 900, 'method' => 'cash', 'paid_at' => today()->toDateString(),
        ]);

        $this->artisan('accounting:verify-guide')->assertFailed();

        $this->assertContains('لا يوجد طبيب صُرف له أكثر من مستحقاته', Cache::get(GuideConformanceService::FAILURES_CACHE_KEY)['failed']);
        $this->assertSame('ledger_integrity', collect((new AlertService)->getAlerts()['finance'])->pluck('type')->unique()->sole());

        Cache::put(GuideConformanceService::FAILURES_CACHE_KEY, ['checked_at' => now()->toDateTimeString(), 'failed' => []]);

        $this->assertSame([], (new AlertService)->getAlerts()['finance']);
    }

    public function test_new_insurers_dedicated_receivable_is_not_flagged_but_a_stray_account_is(): void
    {
        $company = InsuranceCompany::create(['name' => 'شركة تأمين جديدة', 'status' => 'active']);
        app(InsuranceReceivableAccountResolver::class)->resolve($company->id);

        $this->assertTrue($this->checks()['out_of_guide']['passed']);

        Account::create([
            'code' => '1099',
            'name' => 'حساب عشوائي',
            'group' => 'assets',
            'nature' => 'debit',
            'parent_id' => Account::where('code', '1030')->value('id'),
            'is_postable' => true,
            'is_active' => true,
        ]);

        $this->assertSame(['1099 حساب عشوائي'], $this->checks()['out_of_guide']['details']);
    }
}
