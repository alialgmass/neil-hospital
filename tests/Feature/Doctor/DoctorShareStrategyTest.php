<?php

namespace Tests\Feature\Doctor;

use App\Enums\Department;
use App\Enums\EyeSide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Models\Service;
use Modules\Doctor\Enums\FeeType;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Strategies\DoctorShare\CenterPriceStrategy;
use Modules\Doctor\Strategies\DoctorShare\DepartmentFeeStrategy;
use Modules\Doctor\Strategies\DoctorShare\DoctorFeeStrategy;
use Modules\Doctor\Strategies\DoctorShare\DoctorShareContext;
use Modules\Doctor\Strategies\DoctorShare\DoctorShareStrategyResolver;
use Modules\Doctor\Strategies\DoctorShare\InsuranceFixedFeeStrategy;
use Modules\Doctor\Strategies\DoctorShare\NoShareStrategy;
use Modules\Doctor\Strategies\DoctorShare\SurgerySuppliesStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DoctorShareStrategyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every department carries an override here, so this also pins which
     * departments are allowed to use it.
     *
     * @param  class-string  $expected
     */
    #[DataProvider('strategySelection')]
    public function test_it_selects_the_strategy_for_the_case(Department $dept, PayMethod $payMethod, string $expected): void
    {
        $override = ['fee_type' => 'percentage', 'fee_value' => 10];
        $doctor = $this->doctor(deptFees: array_fill_keys(array_column(Department::cases(), 'value'), $override));

        $strategy = app(DoctorShareStrategyResolver::class)->resolve($this->context($doctor, $dept, $payMethod));

        $this->assertInstanceOf($expected, $strategy);
    }

    /** @return array<string, array{Department, PayMethod, class-string}> */
    public static function strategySelection(): array
    {
        return [
            'pentacam' => [Department::Pentacam, PayMethod::Cash, NoShareStrategy::class],
            'insurance surgery' => [Department::Surgery, PayMethod::Insurance, InsuranceFixedFeeStrategy::class],
            'insurance lasik' => [Department::Lasik, PayMethod::Insurance, InsuranceFixedFeeStrategy::class],
            'insurance laser' => [Department::Laser, PayMethod::Insurance, CenterPriceStrategy::class],
            'contract surgery' => [Department::Surgery, PayMethod::Contract, SurgerySuppliesStrategy::class],
            'cash surgery' => [Department::Surgery, PayMethod::Cash, SurgerySuppliesStrategy::class],
            'cash lasik' => [Department::Lasik, PayMethod::Cash, CenterPriceStrategy::class],
            'cash laser' => [Department::Laser, PayMethod::Cash, CenterPriceStrategy::class],
            'clinic' => [Department::Clinic, PayMethod::Cash, DepartmentFeeStrategy::class],
            'labs' => [Department::Labs, PayMethod::Cash, DepartmentFeeStrategy::class],
        ];
    }

    public function test_it_falls_back_to_the_doctor_fee_without_a_department_override(): void
    {
        $context = $this->context($this->doctor(), Department::Clinic);
        $strategy = app(DoctorShareStrategyResolver::class)->resolve($context);

        $this->assertInstanceOf(DoctorFeeStrategy::class, $strategy);
        $this->assertSame(400.0, $strategy->calculate($context));
    }

    public function test_a_fixed_fee_is_earned_on_the_first_payment_only(): void
    {
        $doctor = $this->doctor(FeeType::Fixed, 150);

        $this->assertSame(150.0, $this->share($this->context($doctor, Department::Clinic)));
        $this->assertSame(0.0, $this->share($this->context($doctor, Department::Clinic, isFirstPayment: false)));
    }

    public function test_an_override_with_an_unknown_fee_type_yields_nothing(): void
    {
        $doctor = $this->doctor(deptFees: ['clinic' => ['fee_type' => '', 'fee_value' => 50]]);

        $this->assertSame(0.0, $this->share($this->context($doctor, Department::Clinic)));
    }

    public function test_the_center_price_comes_off_the_first_payment_only(): void
    {
        $service = $this->laserService(['one_eye_price' => 600, 'both_eyes_price' => 900]);
        $doctor = $this->doctor();

        $this->assertSame(400.0, $this->share($this->context($doctor, Department::Laser, serviceId: $service->id, eyeSide: EyeSide::OD)));
        $this->assertSame(100.0, $this->share($this->context($doctor, Department::Laser, serviceId: $service->id, eyeSide: EyeSide::OU)));
        $this->assertSame(1000.0, $this->share($this->context($doctor, Department::Laser, serviceId: $service->id, eyeSide: EyeSide::OD, isFirstPayment: false)));
    }

    public function test_laser_without_a_center_price_uses_the_doctor_fee_not_the_override(): void
    {
        $service = $this->laserService(['center_type' => 'pct']);
        $doctor = $this->doctor(deptFees: ['laser' => ['fee_type' => 'percentage', 'fee_value' => 10]]);

        $this->assertSame(400.0, $this->share($this->context($doctor, Department::Laser, serviceId: $service->id)));
    }

    public function test_the_context_reads_a_plain_table_row(): void
    {
        $context = DoctorShareContext::for($this->doctor(), (object) [
            'id' => 'booking-1', 'dept' => 'lasik', 'pay_method' => 'insurance', 'service_id' => null, 'eye_side' => 'OU',
        ], 1000);

        $this->assertSame(Department::Lasik, $context->dept);
        $this->assertSame(PayMethod::Insurance, $context->payMethod);
        $this->assertTrue($context->isFirstPayment);
    }

    private function share(DoctorShareContext $context): float
    {
        return app(DoctorShareStrategyResolver::class)->resolve($context)->calculate($context);
    }

    /** @param array<string, array{fee_type: string, fee_value: int}> $deptFees */
    private function doctor(FeeType $feeType = FeeType::Percentage, float $feeValue = 40, array $deptFees = []): Doctor
    {
        return new Doctor(['name' => 'د. اختبار', 'fee_type' => $feeType, 'fee_value' => $feeValue, 'dept_fees' => $deptFees]);
    }

    /** @param array<string, mixed> $attributes */
    private function laserService(array $attributes): Service
    {
        return Service::create([
            'name' => 'ليزر', 'dept' => 'laser', 'price' => 1000,
            'center_type' => 'pct', 'center_val' => 50, 'center_share' => 500, 'dr_share' => 500,
            ...$attributes,
        ]);
    }

    private function context(
        Doctor $doctor,
        Department $dept,
        PayMethod $payMethod = PayMethod::Cash,
        ?string $serviceId = null,
        ?EyeSide $eyeSide = null,
        bool $isFirstPayment = true,
    ): DoctorShareContext {
        return new DoctorShareContext($doctor, 'booking-1', $dept, $payMethod, $serviceId, $eyeSide, 1000, $isFirstPayment);
    }
}
