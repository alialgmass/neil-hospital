<?php

namespace Tests\Feature\MedicalRecord;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\MedicalRecord\Models\Episode;
use Tests\TestCase;

/**
 * Ticket 20 — A4 print of one form or the whole episode.
 */
class PrintTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    private Episode $episode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->withoutVite();
        $this->episode = $this->openEpisode();
    }

    public function test_the_episode_prints_the_index_first_then_started_forms_in_catalog_order(): void
    {
        $nurse = $this->userWithRole('nurse');
        $fm06 = $this->startForm($this->episode, 'NIC-MR-FM-06', $nurse);
        $this->startForm($this->episode, 'NIC-MR-FM-06', $nurse);
        $fm04 = $this->startForm($this->episode, 'NIC-MR-FM-04', $nurse);
        $this->actingAs($nurse)->post("/medical-record/forms/{$fm04}/sections/assessment/sign", ['data' => ['chief_complaint' => 'x'], 'idempotency_key' => 'k']);

        $this->actingAs($nurse)->get("/medical-record/episodes/{$this->episode->id}/print")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('medical-record/Print')
                ->has('index', 27)
                ->where('index.0.code', 'NIC-INDEX.01')
                ->has('forms', 3)
                ->where('forms.0.form.code', 'NIC-MR-FM-04')
                ->where('forms.0.sections.0.signed_by_name', $nurse->name)
                ->where('forms.1.form.code', 'NIC-MR-FM-06')
                ->where('forms.1.instance.id', $fm06)
                ->where('forms.2.instance.sequence_no', 2));
    }

    public function test_a_single_form_prints_alone(): void
    {
        $nurse = $this->userWithRole('nurse');
        $fm04 = $this->startForm($this->episode, 'NIC-MR-FM-04', $nurse);

        $this->actingAs($nurse)->get("/medical-record/forms/{$fm04}/print")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('medical-record/Print')->has('index', 0)->has('forms', 1));
    }

    public function test_printing_requires_the_print_permission(): void
    {
        $this->actingAs($this->userWithRole('reception'))
            ->get("/medical-record/episodes/{$this->episode->id}/print")
            ->assertForbidden();
    }
}
