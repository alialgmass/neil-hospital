<?php

namespace Tests\Feature\MedicalRecord;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\MedicalRecord\Models\FormSection;
use Modules\MedicalRecord\Models\Signature;
use Tests\TestCase;

/**
 * Ticket 03 — fill and sign FM-04 (initial nursing assessment) through HTTP.
 */
class SectionSigningTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    private const FM04 = 'NIC-MR-FM-04';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->withoutVite();
    }

    public function test_a_nurse_saves_then_signs_fm04_immediately_with_server_times(): void
    {
        Carbon::setTestNow('2026-12-15 08:00:00');
        $episode = $this->openEpisode();
        $nurse = $this->userWithRole('nurse');

        Carbon::setTestNow('2026-12-15 08:03:00');
        $instanceId = $this->startForm($episode, self::FM04, $nurse);

        $this->actingAs($nurse)
            ->put("/medical-record/forms/{$instanceId}/sections/assessment", [
                'data' => ['chief_complaint' => 'ضعف إبصار', 'mobility' => 'walking'],
                'submitted_at' => '2020-01-01 00:00:00',
            ])
            ->assertRedirect()
            ->assertRedirect()->assertSessionHasNoErrors();

        $section = FormSection::sole();
        $this->assertSame('draft', $section->status->value);
        $this->assertSame('ضعف إبصار', $section->data['chief_complaint']);
        $this->assertNull($section->signed_at);

        Carbon::setTestNow('2026-12-15 08:05:00');
        $this->actingAs($nurse)
            ->post("/medical-record/forms/{$instanceId}/sections/assessment/sign", [
                'data' => ['chief_complaint' => 'ضعف إبصار', 'mobility' => 'walking', 'height_cm' => 170],
                'idempotency_key' => 'sign-1',
                'signed_at' => '2020-01-01 00:00:00',
                'workflow_timestamp' => '2020-01-01 00:00:00',
            ])
            ->assertRedirect()
            ->assertRedirect()->assertSessionHasNoErrors();

        $section->refresh();
        $this->assertSame('signed', $section->status->value);
        $this->assertSame(170, (int) $section->data['height_cm']);
        $this->assertSame('2026-12-15 08:05:00', $section->submitted_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-15 08:05:00', $section->signed_at->format('Y-m-d H:i:s'));
        $this->assertSame($nurse->id, $section->signed_by);
        $this->assertSame('2026-12-15 08:15:00', $section->workflow_timestamp->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-15 08:15:00', $section->available_at->format('Y-m-d H:i:s'));

        $signature = Signature::sole();
        $this->assertSame('sign', $signature->action->value);
        $this->assertSame($nurse->id, $signature->user_id);
        $this->assertSame($nurse->name, $signature->user_name);
        $this->assertSame('inpatient_nurse', $signature->responsibility);
        $this->assertSame('ضعف إبصار', $signature->data_snapshot['chief_complaint']);
        $this->assertFalse($signature->out_of_sequence);

        $this->assertSame('completed', $section->formInstance->status->value);
        $this->assertDatabaseHas('activity_logs', ['module' => 'medical_record', 'action' => 'section_signed']);
    }

    public function test_replaying_a_sign_creates_no_second_signature_and_keeps_the_workflow_time(): void
    {
        Carbon::setTestNow('2026-12-15 08:00:00');
        $episode = $this->openEpisode();
        $nurse = $this->userWithRole('nurse');
        $instanceId = $this->startForm($episode, self::FM04, $nurse);
        $payload = ['data' => ['chief_complaint' => 'ألم'], 'idempotency_key' => 'k-1'];

        $this->actingAs($nurse)->post("/medical-record/forms/{$instanceId}/sections/assessment/sign", $payload)->assertRedirect()->assertSessionHasNoErrors();

        Carbon::setTestNow('2026-12-15 09:30:00');
        $this->actingAs($nurse)->post("/medical-record/forms/{$instanceId}/sections/assessment/sign", $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($nurse)->post("/medical-record/forms/{$instanceId}/sections/assessment/sign", [...$payload, 'idempotency_key' => 'k-2'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, Signature::count());
        $section = FormSection::sole();
        $this->assertSame('2026-12-15 08:00:00', $section->signed_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-15 08:15:00', $section->workflow_timestamp->format('Y-m-d H:i:s'));
    }

    public function test_starting_a_unique_form_twice_reuses_the_instance(): void
    {
        $episode = $this->openEpisode();
        $nurse = $this->userWithRole('nurse');

        $first = $this->startForm($episode, self::FM04, $nurse);
        $second = $this->startForm($episode, self::FM04, $nurse);

        $this->assertSame($first, $second);
        $this->assertSame(1, $episode->formInstances()->count());
    }

    public function test_a_physician_and_an_or_nurse_cannot_save_or_sign_fm04(): void
    {
        $episode = $this->openEpisode();
        $instanceId = $this->startForm($episode, self::FM04, $this->userWithRole('nurse'));

        foreach ([$this->doctorUser(), $this->userWithRole('or_nurse')] as $user) {
            $this->actingAs($user)
                ->put("/medical-record/forms/{$instanceId}/sections/assessment", ['data' => ['chief_complaint' => 'x']])
                ->assertForbidden();
            $this->actingAs($user)
                ->post("/medical-record/forms/{$instanceId}/sections/assessment/sign", ['data' => ['chief_complaint' => 'x'], 'idempotency_key' => 'x'])
                ->assertForbidden();
        }

        $this->assertSame(0, Signature::count());
    }

    public function test_a_user_without_any_fm04_section_cannot_start_the_form(): void
    {
        $episode = $this->openEpisode();

        $this->actingAs($this->userWithRole('or_nurse'))
            ->post("/medical-record/episodes/{$episode->id}/forms/".self::FM04)
            ->assertForbidden();
    }

    public function test_a_signed_section_is_locked_against_plain_saves(): void
    {
        $episode = $this->openEpisode();
        $nurse = $this->userWithRole('nurse');
        $instanceId = $this->startForm($episode, self::FM04, $nurse);

        $this->actingAs($nurse)->post("/medical-record/forms/{$instanceId}/sections/assessment/sign", ['data' => ['chief_complaint' => 'أصلي'], 'idempotency_key' => 'a']);

        $this->actingAs($nurse)
            ->put("/medical-record/forms/{$instanceId}/sections/assessment", ['data' => ['chief_complaint' => 'معدل']])
            ->assertSessionHasErrors('section');

        $this->assertSame('أصلي', FormSection::sole()->data['chief_complaint']);
    }

    public function test_invalid_choice_values_are_rejected(): void
    {
        $episode = $this->openEpisode();
        $nurse = $this->userWithRole('nurse');
        $instanceId = $this->startForm($episode, self::FM04, $nurse);

        $this->actingAs($nurse)
            ->post("/medical-record/forms/{$instanceId}/sections/assessment/sign", ['data' => ['mobility' => 'flying'], 'idempotency_key' => 'b'])
            ->assertSessionHasErrors('data.mobility');

        $this->assertSame(0, Signature::count());
    }

    public function test_the_form_screen_shows_the_section_as_editable_only_for_its_owner(): void
    {
        $episode = $this->openEpisode();
        $nurse = $this->userWithRole('nurse');
        $instanceId = $this->startForm($episode, self::FM04, $nurse);

        $this->actingAs($nurse)->get("/medical-record/forms/{$instanceId}")->assertOk()
            ->assertInertia(fn ($page) => $page->component('medical-record/Form')
                ->where('form.code', self::FM04)
                ->where('sections.0.key', 'assessment')
                ->where('sections.0.can_write', true));

        $this->actingAs($this->doctorUser())->get("/medical-record/forms/{$instanceId}")
            ->assertInertia(fn ($page) => $page->where('sections.0.can_write', false));
    }
}
