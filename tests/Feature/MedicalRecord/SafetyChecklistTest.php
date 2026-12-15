<?php

namespace Tests\Feature\MedicalRecord;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Doctor\Models\Doctor;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\Surgery\Models\Surgery;
use Tests\TestCase;

/**
 * Ticket 10 — FM-16: one shared form, each part signed by its own role; the
 * surgeon parts only by the case's surgeon (or a records manager).
 */
class SafetyChecklistTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    private Episode $episode;

    private User $surgeon;

    private string $instanceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        $booking = $this->makeBooking();
        $this->surgeon = $this->doctorUser();
        Surgery::create(['booking_id' => $booking->id, 'surgeon_id' => Doctor::where('user_id', $this->surgeon->id)->value('id'), 'dept' => 'surgery', 'status' => 'in_progress']);

        $this->episode = $this->openEpisode($booking);
        $this->instanceId = $this->startForm($this->episode, 'NIC-MR-FM-16', $this->userWithRole('or_nurse'));
    }

    private function sign(string $key, User $user)
    {
        return $this->actingAs($user)->post("/medical-record/forms/{$this->instanceId}/sections/{$key}/sign", ['data' => [], 'idempotency_key' => uniqid('', true)]);
    }

    public function test_only_the_case_surgeon_signs_the_surgeon_parts(): void
    {
        $this->sign('time_out_surgeon', $this->doctorUser())->assertForbidden();
        $this->sign('time_out_surgeon', $this->surgeon)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_a_records_manager_may_sign_surgeon_parts_for_any_case(): void
    {
        $manager = $this->doctorUser();
        $manager->givePermissionTo('medical_record.manage');

        $this->sign('sign_out_surgeon', $manager)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_a_non_anesthesiologist_doctor_is_refused_on_anesthesia_parts(): void
    {
        $this->sign('time_out_anesthesia', $this->surgeon)->assertForbidden();
        $this->sign('time_out_anesthesia', $this->doctorUser(isAnesthesiologist: true))->assertRedirect()->assertSessionHasNoErrors();
        $this->sign('sign_out_anesthesia', $this->userWithRole('anesthesiologist'))->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_nurses_sign_only_their_own_parts(): void
    {
        $ward = $this->userWithRole('nurse');
        $or = $this->userWithRole('or_nurse');

        $this->sign('sign_in_or', $ward)->assertForbidden();
        $this->sign('sign_in_ward', $or)->assertForbidden();
        $this->sign('sign_in_ward', $ward)->assertRedirect()->assertSessionHasNoErrors();
        $this->sign('sign_in_or', $or)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_the_form_stays_in_progress_until_every_part_is_signed(): void
    {
        $ward = $this->userWithRole('nurse');
        $or = $this->userWithRole('or_nurse');
        $anesthesia = $this->doctorUser(isAnesthesiologist: true);

        $this->sign('sign_in_ward', $ward);
        $this->sign('sign_in_or', $or);
        $this->sign('time_out_surgeon', $this->surgeon);
        $this->sign('time_out_anesthesia', $anesthesia);
        $this->sign('time_out_nurse', $or);
        $this->sign('sign_out_surgeon', $this->surgeon);
        $this->sign('sign_out_anesthesia', $anesthesia);

        $this->assertSame('in_progress', FormInstance::find($this->instanceId)->status->value);

        $this->sign('sign_out_nurse', $or);

        $this->assertSame('completed', FormInstance::find($this->instanceId)->status->value);
    }

    public function test_one_person_cannot_sign_for_two_parties_of_the_same_form(): void
    {
        $admin = $this->userWithRole('admin');

        $this->sign('sign_in_ward', $admin)->assertRedirect()->assertSessionHasNoErrors();
        $this->sign('sign_in_or', $admin)->assertSessionHasErrors('section');
    }
}
