<?php

namespace Tests\Feature\MedicalRecord;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\FormSection;
use Modules\MedicalRecord\Models\Signature;
use Tests\TestCase;

/**
 * Ticket 04 — chained 15-minute workflow timestamps and the emergency override.
 */
class WorkflowTimestampTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    private Episode $episode;

    private User $nurse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow('2026-12-15 08:00:00');
        $this->episode = $this->openEpisode();
        $this->nurse = $this->userWithRole('nurse');
    }

    private function sign(string $formCode, string $sectionKey, ?User $user = null, array $data = []): FormSection
    {
        $user ??= $this->nurse;
        $instanceId = $this->startForm($this->episode, $formCode, $user);

        $this->actingAs($user)
            ->post("/medical-record/forms/{$instanceId}/sections/{$sectionKey}/sign", ['data' => $data, 'idempotency_key' => uniqid()])
            ->assertRedirect()->assertSessionHasNoErrors();

        return FormSection::query()->where('form_instance_id', $instanceId)->where('section_key', $sectionKey)->sole();
    }

    private function time(FormSection $section): string
    {
        return $section->workflow_timestamp->format('H:i');
    }

    public function test_the_chain_adds_fifteen_minutes_per_step_regardless_of_when_people_sign(): void
    {
        Carbon::setTestNow('2026-12-15 08:01:00');
        $fm04 = $this->sign('NIC-MR-FM-04', 'assessment');

        Carbon::setTestNow('2026-12-15 08:02:00');
        $fall = $this->sign('NIC-INDEX.02', 'assessment');

        Carbon::setTestNow('2026-12-15 11:00:00');
        $morse = $this->sign('NIC-MR-FM-05', 'morse_admission', data: ['previous_fall' => '0', 'ambulatory_aid' => '0', 'iv_access' => '20', 'secondary_diagnosis' => '0', 'mental_status' => '0']);
        $reassess = $this->sign('NIC-MR-FM-05', 'morse_reassess_1', data: ['previous_fall' => '0', 'ambulatory_aid' => '0', 'iv_access' => '0', 'secondary_diagnosis' => '0', 'mental_status' => '0']);

        $this->assertSame('08:15', $this->time($fm04));
        $this->assertSame('08:30', $this->time($fall));
        $this->assertSame('08:30', $this->time($morse));
        $this->assertSame('08:45', $this->time($reassess));

        $this->assertSame('08:02', $fall->signed_at->format('H:i'));
        $this->assertFalse($fall->out_of_sequence);
    }

    public function test_parallel_siblings_both_follow_the_predecessor_and_do_not_block_each_other(): void
    {
        $this->sign('NIC-MR-FM-04', 'assessment');

        $pain = $this->sign('NIC-MR-FM-05', 'pain_assessment');
        $fall = $this->sign('NIC-INDEX.02', 'assessment');

        $this->assertSame('08:30', $this->time($pain));
        $this->assertSame('08:30', $this->time($fall));
        $this->assertFalse($pain->out_of_sequence);
        $this->assertFalse($fall->out_of_sequence);
    }

    public function test_signing_before_the_predecessor_is_allowed_and_flagged_out_of_sequence(): void
    {
        $fall = $this->sign('NIC-INDEX.02', 'assessment');

        $this->assertSame('signed', $fall->status->value);
        $this->assertTrue($fall->out_of_sequence);
        $this->assertSame('08:30', $this->time($fall));
        $this->assertTrue(Signature::sole()->out_of_sequence);

        $fm04 = $this->sign('NIC-MR-FM-04', 'assessment');
        $this->assertSame('08:15', $this->time($fm04));
        $this->assertSame('08:30', $this->time($fall->fresh()));
    }

    public function test_sections_outside_the_workflow_get_no_workflow_time(): void
    {
        $notes = $this->sign('NIC-MR-FM-06', 'notes', data: ['notes' => [['note' => 'المريض مستقر']]]);

        $this->assertNull($notes->workflow_timestamp);
        $this->assertNotNull($notes->signed_at);
    }

    public function test_override_requires_the_permission(): void
    {
        $fall = $this->sign('NIC-INDEX.02', 'assessment');

        $this->actingAs($this->nurse)
            ->post("/medical-record/forms/{$fall->form_instance_id}/sections/assessment/override", ['reason' => 'طوارئ', 'idempotency_key' => 'o-1'])
            ->assertForbidden();

        $this->assertSame(1, Signature::count());
    }

    public function test_override_requires_a_reason_and_records_who_and_why_without_moving_times(): void
    {
        $fall = $this->sign('NIC-INDEX.02', 'assessment');
        $head = $this->userWithRole('nurse');
        $head->givePermissionTo('medical_record.workflow.override');

        $this->actingAs($head)
            ->post("/medical-record/forms/{$fall->form_instance_id}/sections/assessment/override", ['reason' => '', 'idempotency_key' => 'o-1'])
            ->assertSessionHasErrors('reason');

        Carbon::setTestNow('2026-12-15 09:00:00');
        $payload = ['reason' => 'حالة طارئة — التقييم المبدئي تأخر', 'idempotency_key' => 'o-2'];
        $this->actingAs($head)->post("/medical-record/forms/{$fall->form_instance_id}/sections/assessment/override", $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($head)->post("/medical-record/forms/{$fall->form_instance_id}/sections/assessment/override", $payload)->assertRedirect()->assertSessionHasNoErrors();

        $override = Signature::query()->where('action', 'override')->sole();
        $this->assertSame($head->id, $override->user_id);
        $this->assertSame('حالة طارئة — التقييم المبدئي تأخر', $override->reason);
        $this->assertSame('2026-12-15 09:00:00', $override->signed_at->format('Y-m-d H:i:s'));
        $this->assertSame('08:30', $this->time($fall->fresh()));
    }

    public function test_override_applies_only_to_signed_sections(): void
    {
        $head = $this->userWithRole('admin');
        $instanceId = $this->startForm($this->episode, 'NIC-INDEX.02', $head);

        $this->actingAs($head)
            ->post("/medical-record/forms/{$instanceId}/sections/assessment/override", ['reason' => 'x', 'idempotency_key' => 'o-3'])
            ->assertSessionHasErrors('section');
    }
}
