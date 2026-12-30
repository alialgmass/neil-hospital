<?php

namespace Tests\Feature\MedicalRecord;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Booking\Models\Booking;
use Modules\MedicalRecord\Models\Episode;
use Tests\TestCase;

/**
 * Ticket 17 — consents: the patient signs on paper; the scan is attached to
 * the booking's existing medical archive, tagged with the form instance.
 */
class ConsentScanTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    private Episode $episode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->withoutVite();
        Storage::fake('public');
        $this->episode = $this->openEpisode();
    }

    public function test_admission_office_attaches_the_signed_paper_to_the_booking_archive(): void
    {
        $office = $this->userWithRole('admission_office');
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-23', $office);

        $this->actingAs($office)
            ->post("/medical-record/forms/{$instanceId}/scans", ['file' => UploadedFile::fake()->create('rights.pdf', 120, 'application/pdf')])
            ->assertRedirect()->assertSessionHasNoErrors();

        $media = Booking::find($this->episode->booking_id)->getMedia('archive-files');
        $this->assertCount(1, $media);
        $this->assertSame($instanceId, $media[0]->getCustomProperty('medical_form_instance_id'));
        $this->assertSame('NIC-MR-FM-23', $media[0]->getCustomProperty('form_code'));
        $this->assertSame($office->id, $media[0]->getCustomProperty('uploaded_by'));

        $this->actingAs($office)->get("/medical-record/forms/{$instanceId}")
            ->assertInertia(fn ($page) => $page->has('scans', 1)->where('scans.0.name', 'rights')->where('form.accepts_paper_scan', true));
    }

    public function test_users_outside_the_form_cannot_attach_scans(): void
    {
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-23', $this->userWithRole('admission_office'));

        $this->actingAs($this->userWithRole('or_nurse'))
            ->post("/medical-record/forms/{$instanceId}/scans", ['file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertForbidden();
    }

    public function test_forms_without_a_paper_signature_do_not_take_scans(): void
    {
        $nurse = $this->userWithRole('nurse');
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-04', $nurse);

        $this->actingAs($nurse)
            ->post("/medical-record/forms/{$instanceId}/scans", ['file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertNotFound();
    }

    public function test_only_documents_and_images_are_accepted(): void
    {
        $office = $this->userWithRole('admission_office');
        $instanceId = $this->startForm($this->episode, 'NIC-MR-FM-24', $office);

        $this->actingAs($office)
            ->post("/medical-record/forms/{$instanceId}/scans", ['file' => UploadedFile::fake()->create('x.exe', 10, 'application/octet-stream')])
            ->assertSessionHasErrors('file');
    }

    public function test_the_surgeon_and_anesthesiologist_sign_their_declarations(): void
    {
        $surgeon = $this->doctorUser();
        $anesthesia = $this->userWithRole('anesthesiologist');
        $fm24 = $this->startForm($this->episode, 'NIC-MR-FM-24', $surgeon);
        $fm25 = $this->startForm($this->episode, 'NIC-MR-FM-25', $anesthesia);

        $this->actingAs($surgeon)->post("/medical-record/forms/{$fm24}/sections/physician_declaration/sign", ['data' => [], 'idempotency_key' => 'a'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($anesthesia)->post("/medical-record/forms/{$fm25}/sections/physician_declaration/sign", ['data' => [], 'idempotency_key' => 'b'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($surgeon)->post("/medical-record/forms/{$fm25}/sections/physician_declaration/sign", ['data' => [], 'idempotency_key' => 'c'])
            ->assertForbidden();
    }
}
