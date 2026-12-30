<?php

namespace Tests\Feature;

use App\Enums\DemoRequestIntent;
use App\Enums\OrganizationType;
use App\Models\DemoRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class HmsLandingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A running Vite dev server would otherwise render the page head itself.
        config(['inertia.ssr.enabled' => false]);
    }

    /** @return array<string, string> */
    private function validRequest(): array
    {
        return [
            'locale' => 'ar',
            'intent' => DemoRequestIntent::Demo->value,
            'full_name' => 'سارة أحمد',
            'organization_name' => 'مستشفى الاختبار',
            'job_title' => 'مدير التشغيل',
            'phone' => '+966 50 123 4567',
            'email' => 'sara@example.com',
            'organization_type' => OrganizationType::GeneralHospital->value,
            'message' => 'نريد عرضًا للنظام.',
        ];
    }

    public function test_arabic_page_is_the_default(): void
    {
        $this->get(route('hms.show'))
            ->assertOk()
            ->assertSee('<html lang="ar" dir="rtl"', false)
            ->assertInertia(fn (Assert $page) => $page->component('hms/Landing')->where('locale', 'ar'));
    }

    public function test_english_page_is_left_to_right_with_its_own_metadata(): void
    {
        $this->get(route('hms.show', 'en'))
            ->assertOk()
            ->assertSee('<html lang="en" dir="ltr"', false)
            ->assertSee('Hospital Management System', false)
            ->assertSee('hreflang="ar"', false)
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));
    }

    public function test_unknown_language_is_not_found(): void
    {
        $this->get('/hms/fr')->assertNotFound();
    }

    public function test_patient_landing_page_is_unchanged(): void
    {
        $this->get(route('home'))
            ->assertSee('<html lang="ar" dir="rtl"', false)
            ->assertInertia(fn (Assert $page) => $page->component('Welcome'));
    }

    public function test_visitor_can_request_a_demo_and_an_administrator_sees_it(): void
    {
        $this->from(route('hms.show'))
            ->post(route('hms.demo-requests.store'), $this->validRequest())
            ->assertRedirect(route('hms.show'))
            ->assertSessionHasNoErrors();

        Permission::firstOrCreate(['name' => 'settings.manage']);
        $admin = User::factory()->create();
        $admin->givePermissionTo('settings.manage');

        $this->actingAs($admin)->get(route('demo-requests.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/DemoRequests')
                ->where('requests.data.0.full_name', 'سارة أحمد')
                ->where('requests.data.0.organization_name', 'مستشفى الاختبار')
                ->where('requests.data.0.organization_type', 'مستشفى عام')
                ->where('requests.data.0.intent', 'طلب عرض'));
    }

    public function test_message_is_optional(): void
    {
        $this->post(route('hms.demo-requests.store'), [...$this->validRequest(), 'message' => ''])
            ->assertSessionHasNoErrors();
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_details_are_rejected(string $field, string $value): void
    {
        $this->post(route('hms.demo-requests.store'), [...$this->validRequest(), $field => $value])
            ->assertSessionHasErrors($field);

        $this->assertSame(0, DemoRequest::count());
    }

    /** @return array<string, array{string, string}> */
    public static function invalidFields(): array
    {
        return [
            'missing name' => ['full_name', ''],
            'missing organization' => ['organization_name', ''],
            'missing job title' => ['job_title', ''],
            'bad phone' => ['phone', 'abc'],
            'bad email' => ['email', 'not-an-email'],
            'unknown organization type' => ['organization_type', 'spaceship'],
            'unknown intent' => ['intent', 'other'],
            'overlong message' => ['message', str_repeat('a', 2001)],
            'bot filled the hidden field' => ['website', 'https://spam.example'],
        ];
    }

    public function test_errors_follow_the_page_language(): void
    {
        $this->post(route('hms.demo-requests.store'), [...$this->validRequest(), 'full_name' => ''])
            ->assertSessionHasErrors(['full_name' => 'اكتب اسمك الكامل.']);

        $this->post(route('hms.demo-requests.store'), [...$this->validRequest(), 'locale' => 'en', 'full_name' => ''])
            ->assertSessionHasErrors(['full_name' => 'Enter your full name.']);
    }

    public function test_repeated_submissions_are_throttled(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->post(route('hms.demo-requests.store'), $this->validRequest())->assertRedirect();
        }

        $this->post(route('hms.demo-requests.store'), $this->validRequest())->assertTooManyRequests();
    }

    public function test_requests_are_hidden_from_guests_and_unauthorised_staff(): void
    {
        $this->get(route('demo-requests.index'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create())
            ->get(route('demo-requests.index'))
            ->assertForbidden();
    }
}
