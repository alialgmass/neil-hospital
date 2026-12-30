<?php

namespace Tests\Feature\MedicalRecord;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Models\FormSection;
use Modules\MedicalRecord\Models\Signature;
use Tests\TestCase;

/**
 * Tickets 06, 08, 09 — FM-06 nursing notes (repeatable), FM-07 physician
 * assessment, FM-08 drug sheet (prescribe / give / independent check).
 */
class ClinicalFormsTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    private Episode $episode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow('2026-12-15 08:00:00');
        $this->episode = $this->openEpisode();
    }

    private function signSection(string $instanceId, string $key, $user, array $data = [])
    {
        return $this->actingAs($user)->post("/medical-record/forms/{$instanceId}/sections/{$key}/sign", ['data' => $data, 'idempotency_key' => uniqid('', true)]);
    }

    public function test_nursing_notes_are_repeatable_with_sequence_numbers(): void
    {
        $nurse = $this->userWithRole('nurse');

        $first = $this->startForm($this->episode, 'NIC-MR-FM-06', $nurse);
        $second = $this->startForm($this->episode, 'NIC-MR-FM-06', $nurse);

        $this->assertNotSame($first, $second);
        $this->assertSame([1, 2], FormInstance::query()->where('form_code', 'NIC-MR-FM-06')->orderBy('sequence_no')->pluck('sequence_no')->all());
    }

    public function test_verbal_orders_are_countersigned_only_by_a_physician(): void
    {
        $nurse = $this->userWithRole('nurse');
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-06', $nurse);

        $this->signSection($instanceId, 'notes', $nurse, [
            'verbal_order_mode' => 'phone',
            'verbal_orders' => [['time' => '09:10', 'ordered_by' => 'د. أحمد', 'order' => 'Paracetamol 1g IV', 'received_by' => 'ن. سارة', 'read_back' => true]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->signSection($instanceId, 'physician_countersign', $nurse)->assertForbidden();
        $this->signSection($instanceId, 'physician_countersign', $this->doctorUser(), ['comment' => 'تمت المراجعة'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(2, Signature::count());
    }

    public function test_only_a_physician_completes_fm07_and_exam_fields_are_not_copied(): void
    {
        $nurse = $this->userWithRole('nurse');
        $doctor = $this->doctorUser();

        $this->actingAs($nurse)->post("/medical-record/episodes/{$this->episode->id}/forms/NIC-MR-FM-07")->assertForbidden();

        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-07', $doctor);
        $this->signSection($instanceId, 'assessment', $nurse, ['complaints' => 'x'])->assertForbidden();

        $this->signSection($instanceId, 'assessment', $doctor, [
            'complaints' => 'Blurred vision',
            'medical_history' => ['dm', 'htn'],
            'candidate_for_surgery' => 'yes',
            'exam_history' => 'copied from examination',
            'allergies' => 'should be dropped',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $data = FormSection::sole()->data;
        $this->assertSame('Blurred vision', $data['complaints']);
        $this->assertArrayNotHasKey('exam_history', $data);
        $this->assertArrayNotHasKey('allergies', $data);
    }

    public function test_fm07_requires_the_surgery_candidacy_decision_to_sign(): void
    {
        $doctor = $this->doctorUser();
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-07', $doctor);

        $this->signSection($instanceId, 'assessment', $doctor, ['complaints' => 'x'])
            ->assertSessionHasErrors('data.candidate_for_surgery');
    }

    public function test_prescriptions_are_signed_by_a_physician_and_not_by_nursing(): void
    {
        $doctor = $this->doctorUser();
        $nurse = $this->userWithRole('nurse');
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-08', $doctor);
        $drug = ['drug_name' => 'Moxifloxacin', 'dose' => '1 drop', 'route' => 'topical', 'frequency' => 'q6h'];

        $this->signSection($instanceId, 'prescription', $nurse, $drug)->assertForbidden();
        $this->signSection($instanceId, 'prescription', $doctor, $drug)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_a_dose_is_given_by_one_nurse_and_checked_by_another(): void
    {
        $doctor = $this->doctorUser();
        $giver = $this->userWithRole('nurse');
        $checker = $this->userWithRole('nurse');
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-08', $doctor);
        $this->signSection($instanceId, 'prescription', $doctor, ['drug_name' => 'Moxifloxacin', 'dose' => '1 drop', 'route' => 'topical', 'frequency' => 'q6h']);

        Carbon::setTestNow('2026-12-15 10:02:00');
        $this->actingAs($doctor)->post("/medical-record/forms/{$instanceId}/doses", ['date' => '2026-12-15', 'time' => '10:00', 'idempotency_key' => 'd0'])->assertForbidden();

        $this->actingAs($giver)->post("/medical-record/forms/{$instanceId}/doses", ['date' => '2026-12-15', 'time' => '10:00', 'idempotency_key' => 'd1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($giver)->post("/medical-record/forms/{$instanceId}/doses", ['date' => '2026-12-15', 'time' => '10:00', 'idempotency_key' => 'd1'])->assertRedirect()->assertSessionHasNoErrors();

        $section = FormSection::query()->where('section_key', 'administration')->sole();
        $this->assertCount(1, $section->data['doses']);
        $dose = $section->data['doses'][0];
        $this->assertSame($giver->id, $dose['given_by_id']);
        $this->assertSame($giver->name, $dose['given_by']);
        $this->assertSame('2026-12-15 10:02:00', Carbon::parse($dose['given_recorded_at'])->format('Y-m-d H:i:s'));
        $this->assertNull($dose['checked_by_id']);

        $this->actingAs($giver)->post("/medical-record/forms/{$instanceId}/doses/{$dose['id']}/check", ['idempotency_key' => 'c1'])
            ->assertSessionHasErrors('dose');

        Carbon::setTestNow('2026-12-15 10:04:00');
        $this->actingAs($checker)->post("/medical-record/forms/{$instanceId}/doses/{$dose['id']}/check", ['idempotency_key' => 'c2'])->assertRedirect()->assertSessionHasNoErrors();

        $dose = $section->fresh()->data['doses'][0];
        $this->assertSame($checker->id, $dose['checked_by_id']);
        $this->assertSame($checker->name, $dose['checked_by']);
        $this->assertSame('2026-12-15 10:04:00', Carbon::parse($dose['checked_at'])->format('Y-m-d H:i:s'));

        $this->actingAs($this->userWithRole('nurse'))->post("/medical-record/forms/{$instanceId}/doses/{$dose['id']}/check", ['idempotency_key' => 'c3'])
            ->assertSessionHasErrors('dose');

        $this->assertSame(2, Signature::query()->whereHas('section', fn ($q) => $q->where('section_key', 'administration'))->count());
    }

    public function test_administrations_cannot_be_written_through_plain_save_or_sign(): void
    {
        $nurse = $this->userWithRole('nurse');
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-08', $this->doctorUser());

        $this->signSection($instanceId, 'administration', $nurse, ['doses' => [['given_by' => 'someone else']]])->assertForbidden();
        $this->actingAs($nurse)->put("/medical-record/forms/{$instanceId}/sections/administration", ['data' => []])->assertForbidden();
    }
}
