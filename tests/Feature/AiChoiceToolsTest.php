<?php

namespace Tests\Feature;

use App\Ai\Tools\AskUserChoice;
use App\Ai\Tools\ListOptions;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Modules\Admin\Models\Setting;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;
use Modules\Insurance\Enums\CompanyStatus;
use Modules\Insurance\Models\InsuranceCompany;
use Tests\TestCase;

class AiChoiceToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_ask_user_choice_requires_a_selection(): void
    {
        $this->expectException(ValidationException::class);

        $this->askChoice([
            'question' => 'اختر القسم',
            'options' => $this->choiceOptions(),
        ]);
    }

    public function test_ask_user_choice_returns_a_single_selection(): void
    {
        $result = json_decode($this->askChoice([
            'question' => 'اختر القسم',
            'options' => $this->choiceOptions(),
            'selected_option' => 'labs',
        ]), true);

        $this->assertFalse($result['multiple']);
        $this->assertSame([['value' => 'labs', 'label' => 'المعمل']], $result['selected']);
        $this->assertSame(['المعمل'], $result['labels']);
    }

    public function test_ask_user_choice_rejects_an_unknown_single_selection(): void
    {
        $this->expectException(ValidationException::class);

        $this->askChoice([
            'question' => 'اختر القسم',
            'options' => $this->choiceOptions(),
            'selected_option' => 'unknown',
        ]);
    }

    public function test_ask_user_choice_returns_multiple_selections(): void
    {
        $result = json_decode($this->askChoice([
            'question' => 'اختر الأقسام',
            'options' => $this->choiceOptions(),
            'multiple' => true,
            'selected_options' => ['clinic', 'labs'],
        ]), true);

        $this->assertTrue($result['multiple']);
        $this->assertSame(['العيادة', 'المعمل'], $result['labels']);
    }

    public function test_ask_user_choice_requires_at_least_one_multiple_selection(): void
    {
        $this->expectException(ValidationException::class);

        $this->askChoice([
            'question' => 'اختر الأقسام',
            'options' => $this->choiceOptions(),
            'multiple' => true,
            'selected_options' => [],
        ]);
    }

    public function test_ask_user_choice_rejects_unknown_multiple_selections(): void
    {
        $this->expectException(ValidationException::class);

        $this->askChoice([
            'question' => 'اختر الأقسام',
            'options' => $this->choiceOptions(),
            'multiple' => true,
            'selected_options' => ['clinic', 'unknown'],
        ]);
    }

    public function test_list_options_returns_only_enabled_departments(): void
    {
        Setting::setValue('module_enabled_clinic', 'false');

        $result = json_decode($this->listOptions(['type' => 'departments']), true);
        $values = array_column($result['options'], 'value');

        $this->assertNotContains('clinic', $values);
        $this->assertContains('labs', $values);
    }

    public function test_list_options_returns_active_services_for_a_department(): void
    {
        Service::create(['name' => 'فحص عين', 'dept' => 'clinic', 'price' => 120, 'status' => 'active']);
        Service::create(['name' => 'خدمة معطلة', 'dept' => 'clinic', 'price' => 50, 'status' => 'inactive']);
        Service::create(['name' => 'تحليل دم', 'dept' => 'labs', 'price' => 70, 'status' => 'active']);

        $result = json_decode($this->listOptions(['type' => 'services', 'dept' => 'clinic']), true);

        $this->assertSame(['فحص عين'], array_column($result['options'], 'label'));
    }

    public function test_list_options_returns_active_doctors_who_work_in_a_department(): void
    {
        Doctor::create(['name' => 'د. أحمد', 'specialty' => 'عيون', 'is_active' => true, 'departments' => ['clinic']]);
        Doctor::create(['name' => 'د. سارة', 'specialty' => 'تحاليل', 'is_active' => true, 'departments' => ['labs']]);
        Doctor::create(['name' => 'د. ليلى', 'specialty' => 'عام', 'is_active' => true, 'departments' => []]);
        Doctor::create(['name' => 'د. موقوف', 'specialty' => 'عيون', 'is_active' => false, 'departments' => ['clinic']]);

        $result = json_decode($this->listOptions(['type' => 'doctors', 'dept' => 'clinic']), true);
        $labels = array_column($result['options'], 'label');

        $this->assertContains('د. أحمد', $labels);
        $this->assertContains('د. ليلى', $labels);
        $this->assertNotContains('د. سارة', $labels);
        $this->assertNotContains('د. موقوف', $labels);
    }

    public function test_list_options_returns_only_visible_booking_statuses(): void
    {
        Setting::setValue('booking_status_visible_cancelled', 'false');

        $result = json_decode($this->listOptions(['type' => 'booking_statuses']), true);
        $values = array_column($result['options'], 'value');

        $this->assertNotContains('cancelled', $values);
        $this->assertContains('waiting', $values);
    }

    public function test_list_options_returns_pay_methods(): void
    {
        $result = json_decode($this->listOptions(['type' => 'pay_methods']), true);

        $this->assertSame(
            ['cash', 'card', 'transfer', 'insurance', 'contract'],
            array_column($result['options'], 'value'),
        );
    }

    public function test_list_options_returns_only_active_insurance_companies(): void
    {
        InsuranceCompany::create(['name' => 'شركة نشطة', 'code' => 'ACT', 'status' => CompanyStatus::Active->value]);
        InsuranceCompany::create(['name' => 'شركة متوقفة', 'code' => 'INA', 'status' => CompanyStatus::Inactive->value]);

        $result = json_decode($this->listOptions(['type' => 'insurance_companies']), true);

        $this->assertSame(['ACT'], array_column($result['options'], 'description'));
    }

    public function test_list_options_returns_postable_accounts_without_cash_or_parents(): void
    {
        $this->seed(AccountsSeeder::class);

        $result = json_decode($this->listOptions(['type' => 'accounts', 'search' => '52', 'limit' => 50]), true);
        $labels = array_column($result['options'], 'label');

        $this->assertNotEmpty(array_filter($labels, fn (string $label): bool => str_starts_with($label, '5250 ')));
        $this->assertEmpty(array_filter($labels, fn (string $label): bool => str_starts_with($label, '5200 ')));
        $this->assertEmpty(array_filter($this->labelsFor('1010'), fn (string $label): bool => str_starts_with($label, '1010 ')));
    }

    /**
     * @return array<int, string>
     */
    private function labelsFor(string $search): array
    {
        return array_column(json_decode($this->listOptions(['type' => 'accounts', 'search' => $search]), true)['options'], 'label');
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function askChoice(array $arguments): string
    {
        return (string) (new AskUserChoice)->handle(new Request($arguments));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function listOptions(array $arguments): string
    {
        return (string) (new ListOptions)->handle(new Request($arguments));
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function choiceOptions(): array
    {
        return [
            ['value' => 'clinic', 'label' => 'العيادة'],
            ['value' => 'labs', 'label' => 'المعمل'],
        ];
    }
}
