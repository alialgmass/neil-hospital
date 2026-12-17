<?php

namespace Tests\Feature\MedicalRecord;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\MedicalRecord\Catalog\FormCatalog;
use Modules\MedicalRecord\Enums\FormInstanceStatus;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\FormInstance;
use Tests\TestCase;

/**
 * Ticket 16 — discharge, close and cancel an episode.
 */
class EpisodeLifecycleTest extends TestCase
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

    private function manager()
    {
        $manager = $this->userWithRole('nurse');
        $manager->givePermissionTo('medical_record.manage');

        return $manager;
    }

    public function test_a_physician_discharges_with_server_time_and_it_is_idempotent(): void
    {
        $doctor = $this->doctorUser();

        Carbon::setTestNow('2026-12-16 12:00:00');
        $this->actingAs($doctor)->post("/medical-record/episodes/{$this->episode->id}/discharge", ['discharged_at' => '2020-01-01'])
            ->assertRedirect()->assertSessionHasNoErrors();

        Carbon::setTestNow('2026-12-16 15:00:00');
        $this->actingAs($doctor)->post("/medical-record/episodes/{$this->episode->id}/discharge")->assertRedirect();

        $episode = $this->episode->fresh();
        $this->assertSame('discharged', $episode->status->value);
        $this->assertSame('2026-12-16 12:00:00', $episode->discharged_at->format('Y-m-d H:i:s'));
    }

    public function test_nurses_cannot_discharge(): void
    {
        $this->actingAs($this->userWithRole('nurse'))->post("/medical-record/episodes/{$this->episode->id}/discharge")->assertForbidden();
    }

    public function test_closing_with_missing_forms_needs_a_manager_and_a_reason(): void
    {
        $this->actingAs($this->doctorUser())->post("/medical-record/episodes/{$this->episode->id}/discharge");

        $this->actingAs($this->doctorUser())->post("/medical-record/episodes/{$this->episode->id}/close")
            ->assertForbidden();

        $manager = $this->manager();
        $this->actingAs($manager)->post("/medical-record/episodes/{$this->episode->id}/close")
            ->assertSessionHasErrors('reason');

        $this->actingAs($manager)->post("/medical-record/episodes/{$this->episode->id}/close", ['reason' => 'حالة يوم واحد — نماذج غير منطبقة'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $episode = $this->episode->fresh();
        $this->assertSame('closed', $episode->status->value);
        $this->assertSame('حالة يوم واحد — نماذج غير منطبقة', $episode->close_reason);
    }

    public function test_a_complete_record_closes_without_a_reason(): void
    {
        $this->actingAs($this->doctorUser())->post("/medical-record/episodes/{$this->episode->id}/discharge");

        $sequence = 1;
        foreach (FormCatalog::all() as $form) {
            if ($form->isFillable() && $form->requiredForClose) {
                FormInstance::create(['episode_id' => $this->episode->id, 'booking_id' => $this->episode->booking_id, 'form_code' => $form->code, 'form_revision' => $form->revision, 'sequence_no' => 1, 'status' => FormInstanceStatus::Completed]);
                $sequence++;
            }
        }

        $this->actingAs($this->doctorUser())->post("/medical-record/episodes/{$this->episode->id}/close")
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('closed', $this->episode->fresh()->status->value);
    }

    public function test_an_open_episode_must_be_discharged_before_closing(): void
    {
        $this->actingAs($this->manager())->post("/medical-record/episodes/{$this->episode->id}/close", ['reason' => 'x'])
            ->assertSessionHasErrors('episode');
    }

    public function test_cancel_requires_manage_and_a_reason_and_locks_the_record(): void
    {
        $nurse = $this->userWithRole('nurse');
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-04', $nurse);

        $this->actingAs($nurse)->post("/medical-record/episodes/{$this->episode->id}/cancel", ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->manager())->post("/medical-record/episodes/{$this->episode->id}/cancel")->assertSessionHasErrors('reason');
        $this->actingAs($this->manager())->post("/medical-record/episodes/{$this->episode->id}/cancel", ['reason' => 'فُتح بالخطأ'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $this->episode->fresh()->status->value);

        $this->actingAs($nurse)->post("/medical-record/forms/{$instanceId}/sections/assessment/sign", ['data' => [], 'idempotency_key' => 'x'])
            ->assertSessionHasErrors('section');
    }

    public function test_a_closed_record_accepts_no_new_forms(): void
    {
        $this->actingAs($this->doctorUser())->post("/medical-record/episodes/{$this->episode->id}/discharge");
        $this->actingAs($this->manager())->post("/medical-record/episodes/{$this->episode->id}/close", ['reason' => 'x']);

        $this->actingAs($this->userWithRole('nurse'))->post("/medical-record/episodes/{$this->episode->id}/forms/NIC-MR-FM-04")
            ->assertSessionHasErrors('episode');
    }
}
