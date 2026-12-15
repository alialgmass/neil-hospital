<?php

namespace Tests\Feature\MedicalRecord;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\MedicalRecord\Models\FormSection;
use Modules\MedicalRecord\Models\Signature;
use Tests\TestCase;

/**
 * Ticket 05 — amendments keep the original signed data and times.
 */
class AmendmentTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    private User $nurse;

    private string $instanceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->withoutVite();

        Carbon::setTestNow('2026-12-15 08:00:00');
        $episode = $this->openEpisode();
        $this->nurse = $this->userWithRole('nurse');
        $this->instanceId = $this->startForm($episode, 'NIC-MR-FM-04', $this->nurse);

        Carbon::setTestNow('2026-12-15 08:05:00');
        $this->actingAs($this->nurse)
            ->post("/medical-record/forms/{$this->instanceId}/sections/assessment/sign", ['data' => ['chief_complaint' => 'أصلي', 'height_cm' => 170], 'idempotency_key' => 's'])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function amend(User $user, array $payload)
    {
        return $this->actingAs($user)->post("/medical-record/forms/{$this->instanceId}/sections/assessment/amend", $payload);
    }

    public function test_the_signer_amends_with_a_reason_and_the_original_is_kept(): void
    {
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->amend($this->nurse, ['data' => ['chief_complaint' => 'مصحح'], 'reason' => 'خطأ في الإدخال', 'idempotency_key' => 'a1'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $section = FormSection::sole();
        $this->assertSame('amended', $section->status->value);
        $this->assertSame('مصحح', $section->data['chief_complaint']);
        $this->assertSame(170, (int) $section->data['height_cm']);
        $this->assertSame(2, $section->data_version);
        $this->assertSame('2026-12-15 08:05:00', $section->signed_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-15 08:15:00', $section->workflow_timestamp->format('Y-m-d H:i:s'));

        $original = Signature::query()->where('action', 'sign')->sole();
        $this->assertSame('أصلي', $original->data_snapshot['chief_complaint']);
        $this->assertSame(1, $original->data_version);

        $amendment = Signature::query()->where('action', 'amend')->sole();
        $this->assertSame('خطأ في الإدخال', $amendment->reason);
        $this->assertSame(2, $amendment->data_version);
        $this->assertSame('مصحح', $amendment->data_snapshot['chief_complaint']);
        $this->assertSame('2026-12-15 10:00:00', $amendment->signed_at->format('Y-m-d H:i:s'));

        $this->assertDatabaseHas('activity_logs', ['module' => 'medical_record', 'action' => 'section_amended']);
    }

    public function test_amend_requires_a_reason(): void
    {
        $this->amend($this->nurse, ['data' => ['chief_complaint' => 'x'], 'reason' => '', 'idempotency_key' => 'a2'])
            ->assertSessionHasErrors('reason');

        $this->assertSame(1, Signature::count());
    }

    public function test_another_nurse_without_the_amend_permission_cannot_amend(): void
    {
        $this->amend($this->userWithRole('nurse'), ['data' => ['chief_complaint' => 'x'], 'reason' => 'r', 'idempotency_key' => 'a3'])
            ->assertForbidden();
    }

    public function test_a_holder_of_the_amend_permission_can_amend_someone_elses_section(): void
    {
        $head = $this->userWithRole('nurse');
        $head->givePermissionTo('medical_record.amend');

        $this->amend($head, ['data' => ['chief_complaint' => 'رئيسة التمريض'], 'reason' => 'مراجعة', 'idempotency_key' => 'a4'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($head->id, Signature::query()->where('action', 'amend')->sole()->user_id);
    }

    public function test_a_physician_cannot_amend_a_nursing_section_even_with_the_amend_permission_absent(): void
    {
        $this->amend($this->doctorUser(), ['data' => ['chief_complaint' => 'x'], 'reason' => 'r', 'idempotency_key' => 'a5'])
            ->assertForbidden();
    }

    public function test_replaying_an_amendment_does_not_add_a_second_version(): void
    {
        $payload = ['data' => ['chief_complaint' => 'مصحح'], 'reason' => 'خطأ', 'idempotency_key' => 'a6'];
        $this->amend($this->nurse, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->amend($this->nurse, $payload)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, Signature::query()->where('action', 'amend')->count());
        $this->assertSame(2, FormSection::sole()->data_version);
    }

    public function test_an_unsigned_section_cannot_be_amended(): void
    {
        $episode = $this->openEpisode($this->makeBooking('surgery', 'P-900-001'));
        $instanceId = $this->startForm($episode, 'NIC-MR-FM-04', $this->nurse);

        $this->actingAs($this->nurse)
            ->post("/medical-record/forms/{$instanceId}/sections/assessment/amend", ['data' => ['chief_complaint' => 'x'], 'reason' => 'r', 'idempotency_key' => 'a7'])
            ->assertSessionHasErrors('section');
    }

    public function test_the_form_screen_shows_the_full_signature_history(): void
    {
        $this->amend($this->nurse, ['data' => ['chief_complaint' => 'مصحح'], 'reason' => 'خطأ', 'idempotency_key' => 'a8']);

        $this->actingAs($this->nurse)->get("/medical-record/forms/{$this->instanceId}")
            ->assertInertia(fn ($page) => $page
                ->has('sections.0.signatures', 2)
                ->where('sections.0.signatures.0.action', 'sign')
                ->where('sections.0.signatures.1.action', 'amend')
                ->where('sections.0.signatures.1.reason', 'خطأ')
                ->where('sections.0.can_amend', true));
    }
}
