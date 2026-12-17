<?php

namespace Tests\Feature\Ai;

use App\Ai\Agents\HospitalAssistant;
use App\Ai\Tools\CreateTreasuryEntry;
use App\Ai\Tools\GetBookingDetails;
use App\Ai\Tools\GetDoctorDues;
use App\Ai\Tools\GetDoctorsDuesSummary;
use App\Ai\Tools\GetPatientHistory;
use App\Ai\Tools\RecordDoctorPayment;
use App\Ai\Tools\RunReport;
use App\Ai\Tools\SearchBookings;
use App\Ai\Tools\SearchPatients;
use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorClaimsService;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AssistantToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_tools_refuse_users_without_their_permission(): void
    {
        $this->actingAs($this->userWith([]));

        foreach ([new SearchPatients, new SearchBookings, new GetDoctorDues, new CreateTreasuryEntry, new RecordDoctorPayment] as $tool) {
            $result = $this->callTool($tool, ['query' => 'xx', 'doctor_id' => 'x', 'amount' => 1]);

            $this->assertSame('ليس لديك صلاحية لتنفيذ هذا الطلب.', $result['error'] ?? null, $tool::class);
        }
    }

    public function test_agent_only_offers_the_tools_the_user_may_run(): void
    {
        $this->actingAs($this->userWith(['booking.view']));

        $names = collect((new HospitalAssistant)->tools())->map(fn (Tool $tool): string => class_basename($tool));

        $this->assertTrue($names->contains('SearchPatients'));
        $this->assertTrue($names->contains('SearchBookings'));
        $this->assertTrue($names->contains('ListOptions'));
        $this->assertFalse($names->contains('GetDoctorDues'));
        $this->assertFalse($names->contains('CreateTreasuryEntry'));
        $this->assertFalse($names->contains('RecordDoctorPayment'));
    }

    public function test_create_treasury_entry_posts_against_the_given_account(): void
    {
        $this->seed(AccountsSeeder::class);
        $this->actingAs($this->userWith(['treasury.write']));
        $expenseId = Account::where('code', '5250')->value('id');

        $result = $this->callTool(new CreateTreasuryEntry, [
            'type' => 'out',
            'description' => 'قرطاسية',
            'amount' => 120,
            'account_id' => $expenseId,
        ]);

        $journal = JournalEntry::where('idempotency_key', "treasury_entry:{$result['id']}")->firstOrFail();
        $this->assertSame($expenseId, $journal->debit_account_id);
        $this->assertSame(Account::where('code', '1010')->value('id'), $journal->credit_account_id);
    }

    public function test_create_treasury_entry_requires_an_account(): void
    {
        $this->seed(AccountsSeeder::class);
        $this->actingAs($this->userWith(['treasury.write']));

        $this->expectException(ValidationException::class);

        $this->callTool(new CreateTreasuryEntry, ['type' => 'in', 'description' => 'إيداع', 'amount' => 50]);
    }

    public function test_run_report_checks_the_reports_own_permission(): void
    {
        $this->actingAs($this->userWith(['reports.clinical']));

        $result = $this->callTool(new RunReport, ['report' => 'doctor_claims']);

        $this->assertSame('ليس لديك صلاحية لعرض هذا التقرير.', $result['error']);
    }

    public function test_search_patients_matches_name_phone_and_national_id_once_per_patient(): void
    {
        $this->actingAs($this->userWith(['booking.view']));

        $this->booking(['patient_name' => 'أحمد محمود', 'national_id' => '29001011234567', 'visit_date' => '2026-11-01']);
        $this->booking(['patient_name' => 'أحمد محمود', 'national_id' => '29001011234567', 'visit_date' => '2026-12-01']);
        $this->booking(['patient_name' => 'سارة علي', 'patient_phone' => '01001234567']);

        $byName = $this->callTool(new SearchPatients, ['query' => 'أحمد']);
        $this->assertSame(1, $byName['total']);
        $this->assertSame(2, $byName['patients'][0]['visits_found']);
        $this->assertSame('2026-12-01', $byName['patients'][0]['last_visit']);

        $this->assertSame('سارة علي', $this->callTool(new SearchPatients, ['query' => '0100123'])['patients'][0]['patient_name']);
        $this->assertSame(1, $this->callTool(new SearchPatients, ['query' => '2900101'])['total']);
    }

    public function test_patient_history_hides_amounts_without_the_prices_permission(): void
    {
        $this->actingAs($this->userWith(['booking.view']));

        $booking = $this->booking(['price' => 500, 'paid_amount' => 200]);

        $result = $this->callTool(new GetPatientHistory, ['file_no' => $booking->file_no]);

        $this->assertSame(1, $result['total_visits']);
        $this->assertArrayNotHasKey('price', $result['visits'][0]);
        $this->assertArrayNotHasKey('totals', $result);
    }

    public function test_patient_history_includes_amounts_and_totals_with_the_prices_permission(): void
    {
        $this->actingAs($this->userWith(['booking.view', 'booking.view_prices']));

        $first = $this->booking(['national_id' => '1', 'price' => 500, 'paid_amount' => 200, 'visit_date' => '2026-11-01']);
        $this->booking(['national_id' => '1', 'price' => 300, 'paid_amount' => 300, 'visit_date' => '2026-12-01']);

        $result = $this->callTool(new GetPatientHistory, ['file_no' => $first->file_no]);

        $this->assertSame(2, $result['total_visits']);
        $this->assertEquals(300, $result['visits'][0]['price']);
        $this->assertEquals(800, $result['totals']['price']);
        $this->assertEquals(500, $result['totals']['paid_amount']);
    }

    public function test_patient_history_links_files_without_a_national_id_by_name_and_phone(): void
    {
        $this->actingAs($this->userWith(['booking.view']));

        $first = $this->booking(['patient_name' => 'هدى', 'patient_phone' => '0111', 'visit_date' => '2026-11-01']);
        $this->booking(['patient_name' => 'هدى', 'patient_phone' => '0111', 'visit_date' => '2026-12-01']);
        $this->booking(['patient_name' => 'شخص آخر', 'patient_phone' => '0111']);

        $result = $this->callTool(new GetPatientHistory, ['file_no' => $first->file_no]);

        $this->assertSame(2, $result['total_visits']);
    }

    public function test_search_bookings_filters_counts_and_flags_truncation(): void
    {
        $this->actingAs($this->userWith(['booking.view', 'booking.view_prices']));

        $doctor = Doctor::create(['name' => 'د. سامي', 'fee_type' => 'percentage', 'fee_value' => 50]);

        foreach (range(1, 3) as $day) {
            $this->booking(['dept' => 'clinic', 'doctor_id' => $doctor->id, 'visit_date' => "2026-11-0{$day}", 'price' => 100, 'paid_amount' => 100]);
        }
        $this->booking(['dept' => 'labs', 'visit_date' => '2026-11-02', 'price' => 50]);
        $this->booking(['dept' => 'clinic', 'visit_date' => '2026-10-15']);
        $this->booking(['dept' => 'clinic', 'doctor_id' => $doctor->id, 'visit_date' => '2026-11-03', 'status' => 'cancelled']);

        $result = $this->callTool(new SearchBookings, [
            'from' => '2026-11-01',
            'to' => '2026-11-30',
            'dept' => 'clinic',
            'doctor_id' => $doctor->id,
            'limit' => 2,
        ]);

        $this->assertSame(3, $result['total']);
        $this->assertTrue($result['truncated']);
        $this->assertCount(2, $result['bookings']);
        $this->assertSame('2026-11-03', $result['bookings'][0]['visit_date']);
        $this->assertEquals(300, $result['totals']['price']);
        $this->assertSame('د. سامي', $result['bookings'][0]['doctor']);
    }

    public function test_booking_details_finds_a_booking_by_file_number_or_id(): void
    {
        $this->actingAs($this->userWith(['booking.view']));

        $this->booking(['file_no' => 'MRN-1', 'service_name' => 'كشف', 'national_id' => '123']);
        $booking = $this->booking(['file_no' => 'MRN-2', 'service_name' => 'ليزر']);

        $this->assertSame('كشف', $this->callTool(new GetBookingDetails, ['file_no' => 'MRN-1'])['service']);
        $this->assertSame('MRN-2', $this->callTool(new GetBookingDetails, ['booking_id' => $booking->id])['file_no']);
        $this->assertSame('لم يتم العثور على الحجز.', $this->callTool(new GetBookingDetails, ['file_no' => 'missing'])['error']);
    }

    public function test_doctor_dues_match_the_claims_service_and_resolve_a_doctor_by_name(): void
    {
        $this->actingAs($this->userWith(['drpayments.view']));

        $doctor = Doctor::create(['name' => 'د. منى عادل', 'fee_type' => 'percentage', 'fee_value' => 40]);
        $this->booking(['dept' => 'clinic', 'doctor_id' => $doctor->id, 'visit_date' => '2026-11-05', 'price' => 1000, 'paid_amount' => 1000]);
        $this->booking(['dept' => 'clinic', 'doctor_id' => $doctor->id, 'visit_date' => '2026-11-06', 'price' => 500, 'paid_amount' => 500]);

        $expected = app(DoctorClaimsService::class)->calculateClaims($doctor->id, '2026-11-01', '2026-11-30');

        $result = $this->callTool(new GetDoctorDues, ['doctor_name' => 'منى', 'from' => '2026-11-01', 'to' => '2026-11-30']);

        $this->assertSame($doctor->id, $result['doctor']['id']);
        $this->assertSame(2, $result['cases_count']);
        $this->assertEquals($expected['total_claims'], $result['total_dues']);
        $this->assertEquals($expected['net_due'], $result['net_due']);
        $this->assertEquals(600.0, $result['total_dues']);
        $this->assertCount(1, $result['by_department']);
    }

    public function test_doctor_dues_asks_to_disambiguate_a_name_matching_several_doctors(): void
    {
        $this->actingAs($this->userWith(['drpayments.view']));

        Doctor::create(['name' => 'د. أحمد سعيد', 'fee_type' => 'percentage', 'fee_value' => 40]);
        Doctor::create(['name' => 'د. أحمد كمال', 'fee_type' => 'percentage', 'fee_value' => 40]);

        $result = $this->callTool(new GetDoctorDues, ['doctor_name' => 'أحمد']);

        $this->assertCount(2, $result['candidates']);
    }

    public function test_doctors_dues_summary_ranks_doctors_by_net_due(): void
    {
        $this->actingAs($this->userWith(['drpayments.view']));

        $low = Doctor::create(['name' => 'د. قليل', 'fee_type' => 'percentage', 'fee_value' => 10]);
        $high = Doctor::create(['name' => 'د. كثير', 'fee_type' => 'percentage', 'fee_value' => 50]);
        Doctor::create(['name' => 'د. بدون حالات', 'fee_type' => 'percentage', 'fee_value' => 50]);

        $this->booking(['dept' => 'clinic', 'doctor_id' => $low->id, 'visit_date' => '2026-11-05', 'price' => 1000, 'paid_amount' => 1000]);
        $this->booking(['dept' => 'clinic', 'doctor_id' => $high->id, 'visit_date' => '2026-11-05', 'price' => 1000, 'paid_amount' => 1000]);

        $result = $this->callTool(new GetDoctorsDuesSummary, ['from' => '2026-11-01', 'to' => '2026-11-30']);

        $this->assertSame(2, $result['doctors_count']);
        $this->assertSame('د. كثير', $result['doctors'][0]['doctor']);
        $this->assertEquals(600.0, $result['totals']['total_dues']);
    }

    public function test_claims_calculation_preloads_per_booking_lookups(): void
    {
        $doctor = Doctor::create(['name' => 'د. أداء', 'fee_type' => 'percentage', 'fee_value' => 40]);

        foreach (range(1, 40) as $i) {
            $this->booking(['dept' => $i % 2 ? 'clinic' : 'surgery', 'doctor_id' => $doctor->id, 'visit_date' => '2026-11-05', 'price' => 1000, 'paid_amount' => 1000]);
        }

        $service = app(DoctorClaimsService::class);

        DB::enableQueryLog();
        $service->calculateClaims($doctor->id, '2026-11-01', '2026-11-30');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(15, $queries, "calculateClaims ran {$queries} queries for 40 bookings.");
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function callTool(Tool $tool, array $arguments): array
    {
        return json_decode((string) $tool->handle(new Request($arguments)), true);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function booking(array $attributes = []): Booking
    {
        return Booking::create([
            'file_no' => 'MRN-'.uniqid(),
            'patient_name' => 'مريض',
            'dept' => 'clinic',
            'visit_date' => '2026-11-01',
            'price' => 100,
            'discount' => 0,
            'ins_amount' => 0,
            'paid_amount' => 0,
            'pay_method' => 'cash',
            'pay_status' => ($attributes['paid_amount'] ?? 0) > 0 ? 'paid' : 'unpaid',
            'status' => 'completed',
            ...$attributes,
        ]);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
            $user->givePermissionTo($permission);
        }

        return $user;
    }
}
