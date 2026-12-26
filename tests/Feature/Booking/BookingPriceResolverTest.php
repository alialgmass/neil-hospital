<?php

namespace Tests\Feature\Booking;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Insurance\Models\InsuranceCompany;
use Modules\Insurance\Models\PriceList;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BookingPriceResolverTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    private InsuranceCompany $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $this->service = Service::create([
            'name' => 'مياه بيضاء', 'dept' => 'clinic',
            'price' => 1000, 'one_eye_price' => 1000, 'both_eyes_price' => 1800,
            'ins_price' => 1200,
        ]);
        $this->company = InsuranceCompany::create(['name' => 'شركة التأمين', 'coverage_pct' => 80]);
    }

    /** @param  array<int, string>  $permissions */
    private function userWith(array $permissions): User
    {
        $role = Role::firstOrCreate(['name' => 'clerk-'.md5(implode(',', $permissions)), 'guard_name' => 'web']);

        foreach ($permissions as $name) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function priceList(float $itemPrice, float $coverage = 90): PriceList
    {
        $list = PriceList::create([
            'name' => 'عقد الشركة', 'type' => 'insurance', 'ins_company_id' => $this->company->id,
            'ins_coverage' => $coverage, 'is_active' => true,
        ]);
        $list->items()->create(['service_id' => $this->service->id, 'price' => $itemPrice]);

        return $list;
    }

    /** @param  array<string, mixed>  $overrides */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'patient_name' => 'مريض', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => '2026-12-07',
            'service_id' => $this->service->id, 'price' => 1000, 'discount' => 0, 'ins_amount' => 0,
            'paid_amount' => 0, 'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
        ], $overrides);
    }

    public function test_an_insurance_booking_takes_the_price_list_price(): void
    {
        $this->priceList(700);

        $this->actingAs($this->userWith(['booking.create']))->post('/booking', $this->payload([
            'pay_method' => 'insurance', 'ins_company_id' => $this->company->id, 'ins_amount' => 630,
        ]))->assertSessionHasNoErrors();

        $this->assertEquals(700, (float) Booking::firstOrFail()->price);
    }

    public function test_a_price_list_price_is_not_doubled_for_both_eyes(): void
    {
        $this->priceList(700);

        $this->actingAs($this->userWith(['booking.create']))->post('/booking', $this->payload([
            'eye_side' => 'OU', 'pay_method' => 'insurance', 'ins_company_id' => $this->company->id, 'ins_amount' => 630,
        ]))->assertSessionHasNoErrors();

        $this->assertEquals(700, (float) Booking::firstOrFail()->price);
    }

    public function test_labs_insurance_lines_are_not_doubled_for_both_eyes(): void
    {
        $this->priceList(700);
        $other = Service::create(['name' => 'تحليل', 'dept' => 'labs', 'price' => 100, 'ins_price' => 150]);

        $this->actingAs($this->userWith(['booking.create']))->post('/booking', $this->payload([
            'dept' => 'labs', 'eye_side' => 'OU', 'service_ids' => [$this->service->id, $other->id],
            'pay_method' => 'insurance', 'ins_company_id' => $this->company->id, 'ins_amount' => 0,
        ]))->assertSessionHasNoErrors();

        $this->assertEquals(850, (float) Booking::firstOrFail()->price);
    }

    public function test_paying_an_unpriced_insurance_booking_takes_the_price_list_price(): void
    {
        $this->priceList(700);
        $user = $this->userWith(['booking.create', 'booking.pay']);
        $this->actingAs($user)->post('/booking', $this->payload([
            'eye_side' => 'OU', 'pay_method' => 'insurance', 'ins_company_id' => $this->company->id,
        ]))->assertSessionHasNoErrors();
        $booking = Booking::firstOrFail();
        Booking::whereKey($booking->id)->update(['price' => 0]);

        $this->actingAs($user)->patch("/booking/{$booking->id}/pay", ['paid_amount' => 100, 'pay_method' => 'insurance'])
            ->assertSessionHasNoErrors();

        $this->assertEquals(700, (float) $booking->fresh()->price);
        $this->assertSame(PayStatus::Partial, $booking->fresh()->pay_status);
    }

    public function test_a_service_off_the_price_list_keeps_its_insurance_price(): void
    {
        $this->priceList(700);
        $other = Service::create(['name' => 'ليزر', 'dept' => 'clinic', 'price' => 400, 'ins_price' => 500]);

        $this->actingAs($this->userWith(['booking.create']))->post('/booking', $this->payload([
            'service_id' => $other->id, 'pay_method' => 'insurance', 'ins_company_id' => $this->company->id, 'ins_amount' => 0,
        ]))->assertSessionHasNoErrors();

        $this->assertEquals(500, (float) Booking::firstOrFail()->price);
    }

    public function test_labs_lines_take_the_price_list_price(): void
    {
        $this->priceList(700);
        $other = Service::create(['name' => 'تحليل', 'dept' => 'labs', 'price' => 100, 'ins_price' => 150]);

        $this->actingAs($this->userWith(['booking.create']))->post('/booking', $this->payload([
            'dept' => 'labs', 'service_ids' => [$this->service->id, $other->id],
            'pay_method' => 'insurance', 'ins_company_id' => $this->company->id, 'ins_amount' => 0,
        ]))->assertSessionHasNoErrors();

        $booking = Booking::firstOrFail();
        $this->assertEquals(850, (float) $booking->price);
        $this->assertEqualsCanonicalizing([700.0, 150.0], $booking->services()->pluck('price')->map(fn ($p) => (float) $p)->all());
    }

    public function test_a_self_paid_booking_drops_the_insurer_and_its_share(): void
    {
        $this->actingAs($this->userWith(['booking.create']))->post('/booking', $this->payload([
            'ins_company_id' => $this->company->id, 'ins_amount' => 300,
        ]))->assertSessionHasNoErrors();

        $booking = Booking::firstOrFail();
        $this->assertNull($booking->ins_company_id);
        $this->assertEquals(0, (float) $booking->ins_amount);
    }

    public function test_a_typed_price_is_kept_for_a_user_who_may_edit_prices(): void
    {
        $this->actingAs($this->userWith(['booking.create', 'booking.edit_prices']))
            ->post('/booking', $this->payload(['price' => 850]))
            ->assertSessionHasNoErrors();

        $this->assertEquals(850, (float) Booking::firstOrFail()->price);
    }

    public function test_a_typed_price_is_ignored_without_the_permission(): void
    {
        $this->actingAs($this->userWith(['booking.create']))
            ->post('/booking', $this->payload(['price' => 850]))
            ->assertSessionHasNoErrors();

        $this->assertEquals(1000, (float) Booking::firstOrFail()->price);
    }

    public function test_editing_an_unpaid_booking_keeps_its_price_after_the_catalog_changes(): void
    {
        $user = $this->userWith(['booking.create', 'booking.edit']);
        $this->actingAs($user)->post('/booking', $this->payload())->assertSessionHasNoErrors();
        $booking = Booking::firstOrFail();

        $this->service->update(['price' => 1500, 'one_eye_price' => 1500]);

        $this->actingAs($user)->put("/booking/{$booking->id}", $this->payload(['patient_phone' => '01000000000']))
            ->assertSessionHasNoErrors();

        $this->assertEquals(1000, (float) $booking->fresh()->price);
    }

    public function test_changing_the_service_reprices_the_booking(): void
    {
        $user = $this->userWith(['booking.create', 'booking.edit']);
        $this->actingAs($user)->post('/booking', $this->payload())->assertSessionHasNoErrors();
        $booking = Booking::firstOrFail();
        $other = Service::create(['name' => 'ليزر', 'dept' => 'clinic', 'price' => 400, 'one_eye_price' => 400]);

        $this->actingAs($user)->put("/booking/{$booking->id}", $this->payload(['service_id' => $other->id]))
            ->assertSessionHasNoErrors();

        $this->assertEquals(400, (float) $booking->fresh()->price);
    }

    public function test_discount_and_insurance_share_cannot_exceed_the_price(): void
    {
        $this->actingAs($this->userWith(['booking.create']))
            ->post('/booking', $this->payload(['discount' => 600, 'pay_method' => 'insurance', 'ins_company_id' => $this->company->id, 'ins_amount' => 700]))
            ->assertSessionHasErrors('price');

        $this->assertSame(0, Booking::count());
    }

    public function test_the_pay_status_of_a_new_booking_follows_the_collected_amount(): void
    {
        $user = $this->userWith(['booking.create']);

        $this->actingAs($user)->post('/booking', $this->payload(['paid_amount' => 400, 'pay_status' => 'paid']))
            ->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/booking', $this->payload(['paid_amount' => 0, 'pay_status' => 'paid']))
            ->assertSessionHasNoErrors();

        $statuses = Booking::orderBy('paid_amount', 'desc')->pluck('pay_status')->all();
        $this->assertSame([PayStatus::Partial, PayStatus::Unpaid], $statuses);
    }
}
