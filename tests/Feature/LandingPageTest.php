<?php

namespace Tests\Feature;

use App\Enums\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Admin\Enums\SystemModule;
use Modules\Admin\Models\Setting;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class LandingPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A running Vite dev server would otherwise render the page head itself.
        config(['inertia.ssr.enabled' => false]);
    }

    public function test_guest_sees_the_landing_page(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Welcome')
                ->missing('canRegister'));
    }

    public function test_signed_in_user_sees_the_landing_page_without_being_redirected(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Welcome'));
    }

    public function test_saved_contact_details_are_shown(): void
    {
        Setting::setValue('hospital_phone', '01008607620');
        Setting::setValue('hospital_email', 'info@example.com');
        Setting::setValue('hospital_address', 'المنيا، مصر');

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('contact.phone', '01008607620')
            ->where('contact.email', 'info@example.com')
            ->where('contact.address', 'المنيا، مصر'));
    }

    public function test_empty_and_missing_contact_details_are_null(): void
    {
        Setting::setValue('hospital_phone', '');
        Setting::setValue('hospital_email', '   ');
        Setting::where('key', 'hospital_address')->delete();

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('contact.phone', null)
            ->where('contact.email', null)
            ->where('contact.address', null));
    }

    public function test_internal_settings_are_not_exposed(): void
    {
        Setting::setValue('hospital_tax_no', 'TAX-998877');

        $this->get(route('home'))
            ->assertDontSee('TAX-998877')
            ->assertInertia(fn (Assert $page) => $page->where('contact', fn ($contact) => collect($contact)->keys()->all() === [
                'about', 'phone', 'phone_dial', 'whatsapp', 'email', 'address', 'map_url', 'working_hours',
            ]));
    }

    public function test_enabled_departments_are_listed_with_a_description(): void
    {
        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->has('services', 6)
            ->where('services.0.value', Department::Clinic->value)
            ->where('services.0.label', 'العيادة')
            ->where('services', fn ($services) => collect($services)->every(
                fn (array $service): bool => filled($service['description'])
            )));
    }

    public function test_department_of_a_disabled_module_is_not_listed(): void
    {
        Setting::setValue(SystemModule::Lasik->settingKey(), 'false', 'modules');

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->has('services', 5)
            ->where('services', fn ($services) => ! collect($services)->pluck('value')->contains(Department::Lasik->value)));
    }

    public function test_page_loads_when_every_department_is_disabled(): void
    {
        foreach (Department::cases() as $department) {
            Setting::setValue($department->module()->settingKey(), 'false', 'modules');
        }

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('services', 0));
    }

    public function test_public_details_saved_in_settings_appear_and_can_be_cleared(): void
    {
        Permission::firstOrCreate(['name' => 'settings.manage']);
        $admin = User::factory()->create();
        $admin->givePermissionTo('settings.manage');

        $this->actingAs($admin)->post('/settings', ['settings' => [
            ['key' => 'hospital_about', 'value' => 'مركز متخصص في طب العيون'],
            ['key' => 'hospital_working_hours', 'value' => 'السبت إلى الخميس'],
        ]])->assertRedirect();

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('contact.about', 'مركز متخصص في طب العيون')
            ->where('contact.working_hours', 'السبت إلى الخميس'));

        $this->actingAs($admin)->post('/settings', ['settings' => [
            ['key' => 'hospital_about', 'value' => ''],
        ]])->assertRedirect();

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('contact.about', null));
    }

    public function test_user_without_permission_cannot_change_public_details(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/settings', ['settings' => [['key' => 'hospital_about', 'value' => 'x']]])
            ->assertForbidden();
    }

    public function test_settings_screen_offers_the_new_fields(): void
    {
        Permission::firstOrCreate(['name' => 'settings.manage']);
        $admin = User::factory()->create();
        $admin->givePermissionTo('settings.manage');

        $this->actingAs($admin)->get('/settings')->assertInertia(fn (Assert $page) => $page
            ->has('allSettings.hospital_about')
            ->has('allSettings.hospital_whatsapp')
            ->has('allSettings.hospital_map_url')
            ->has('allSettings.hospital_working_hours'));
    }

    #[DataProvider('mapLinks')]
    public function test_only_web_map_links_are_published(string $saved, ?string $published): void
    {
        Setting::setValue('hospital_map_url', $saved);

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('contact.map_url', $published));
    }

    /** @return array<string, array{string, ?string}> */
    public static function mapLinks(): array
    {
        return [
            'https' => ['https://maps.app.goo.gl/abc123', 'https://maps.app.goo.gl/abc123'],
            'script' => ['javascript:alert(1)', null],
            'script disguised as a host' => ['javascript://example.com/%0Aalert(1)', null],
            'plain text' => ['بجوار المحطة', null],
        ];
    }

    #[DataProvider('whatsappNumbers')]
    public function test_whatsapp_number_is_published_in_international_form(string $saved, ?string $published): void
    {
        Setting::setValue('hospital_whatsapp', $saved);

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('contact.whatsapp', $published));
    }

    /** @return array<string, array{string, ?string}> */
    public static function whatsappNumbers(): array
    {
        return [
            'local' => ['010 0860 7620', '201008607620'],
            'international' => ['+20 100 860 7620', '201008607620'],
            'international with 00' => ['00201008607620', '201008607620'],
            'arabic digits' => ['٠١٠٠٨٦٠٧٦٢٠', '201008607620'],
            'international with a kept zero' => ['+20 010 0860 7620', '201008607620'],
            'missing leading zero' => ['1008607620', '201008607620'],
            'landline' => ['0862345678', null],
            'too short' => ['12345', null],
            'text' => ['لا يوجد', null],
        ];
    }

    public function test_phone_typed_in_arabic_digits_is_dialable(): void
    {
        Setting::setValue('hospital_phone', '٠١٠٠٨٦٠٧٦٢٠');

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('contact.phone', '01008607620')
            ->where('contact.phone_dial', '01008607620'));
    }

    #[DataProvider('phoneNumbers')]
    public function test_first_listed_phone_number_is_dialled(string $saved, ?string $dialled): void
    {
        Setting::setValue('hospital_phone', $saved);

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('contact.phone_dial', $dialled));
    }

    /** @return array<string, array{string, ?string}> */
    public static function phoneNumbers(): array
    {
        return [
            'spaced' => ['010 0860 7620', '01008607620'],
            'landline with dash' => ['086-2345678', '0862345678'],
            'international' => ['+20 100 860 7620', '+201008607620'],
            'hotline' => ['19555', '19555'],
            'slash separated' => ['01008607620 / 01112345678', '01008607620'],
            'dash separated landlines' => ['086-2345678 - 086-2345679', '0862345678'],
            'space separated' => ['01008607620 01112345678', '01008607620'],
            'word separated' => ['01008607620 أو 01112345678', '01008607620'],
            'leading label' => ['ت/ 01008607620', '01008607620'],
            'text only' => ['لا يوجد', null],
        ];
    }

    public function test_initial_html_describes_the_hospital(): void
    {
        Setting::setValue('hospital_name', "مركز \"النيل\"\nللعيون");
        Setting::setValue('hospital_specialty', 'طب العيون');
        Setting::setValue('hospital_about', 'مركز متخصص <b>في</b> العيون');

        $this->get(route('home'))
            ->assertSee('<title>مركز &quot;النيل&quot; للعيون</title>', false)
            ->assertSee('<meta data-inertia="description" name="description" content="مركز &quot;النيل&quot; للعيون - طب العيون - مركز متخصص &lt;b&gt;في&lt;/b&gt; العيون">', false);
    }

    public function test_description_falls_back_to_the_address(): void
    {
        Setting::setValue('hospital_name', 'مركز النيل');
        Setting::setValue('hospital_specialty', 'طب وجراحة العيون');
        Setting::setValue('hospital_address', 'المنيا، مصر');
        Setting::setValue('hospital_about', '');

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('seo.description', 'مركز النيل - طب وجراحة العيون - المنيا، مصر'));
    }

    public function test_title_uses_the_specialty_when_the_name_is_empty(): void
    {
        Setting::setValue('hospital_name', '');
        Setting::setValue('hospital_specialty', 'طب وجراحة العيون');

        $this->get(route('home'))->assertSee('<title>طب وجراحة العيون</title>', false);
    }

    public function test_other_pages_keep_the_application_title(): void
    {
        $this->get(route('login'))
            ->assertSee('<title>'.config('app.name').'</title>', false)
            ->assertDontSee('name="description"', false);
    }
}
