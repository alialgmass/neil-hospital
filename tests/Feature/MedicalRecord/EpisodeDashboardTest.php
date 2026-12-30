<?php

namespace Tests\Feature\MedicalRecord;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Ticket 07 — the medical-record tab dashboard.
 */
class EpisodeDashboardTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    private function signAt(string $time, string $instanceId, string $key, $user, array $data = []): void
    {
        Carbon::setTestNow("2026-12-15 {$time}:00");
        $this->actingAs($user)
            ->post("/medical-record/forms/{$instanceId}/sections/{$key}/sign", ['data' => $data, 'idempotency_key' => uniqid('', true)])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function dashboard(string $fileNo, $user): array
    {
        $props = null;
        $this->actingAs($user)->get("/booking/patient/{$fileNo}")
            ->assertInertia(function ($page) use (&$props) {
                $props = $page->toArray()['props']['medical_record'];
            });

        return $props;
    }

    public function test_a_partly_signed_shared_form_shows_who_it_is_awaiting(): void
    {
        Carbon::setTestNow('2026-12-15 08:00:00');
        $episode = $this->openEpisode();
        $ward = $this->userWithRole('nurse');
        $instanceId = $this->startForm($episode, 'NIC-MR-FM-10', $ward);
        $this->signAt('08:10', $instanceId, 'ward_nurse', $ward);

        $form = collect($this->dashboard($episode->file_no, $ward)['episodes'][0]['forms'])->firstWhere('code', 'NIC-MR-FM-10');

        $this->assertSame('in_progress', $form['status']);
        $this->assertSame(['تمريض العمليات'], $form['awaiting']);
    }

    public function test_missing_signatures_are_counted_per_department_for_started_forms(): void
    {
        $episode = $this->openEpisode();
        $or = $this->userWithRole('or_nurse');
        $this->startForm($episode, 'NIC-MR-FM-16', $or);

        $missing = collect($this->dashboard($episode->file_no, $or)['episodes'][0]['missing_signatures'])->pluck('count', 'label');

        $this->assertSame(2, $missing['الجراح']);
        $this->assertSame(2, $missing['طبيب التخدير']);
        $this->assertSame(3, $missing['تمريض العمليات']);
        $this->assertSame(1, $missing['تمريض القسم الداخلي']);
    }

    public function test_the_timeline_is_ordered_by_actual_signing_time_with_amendments(): void
    {
        Carbon::setTestNow('2026-12-15 08:00:00');
        $episode = $this->openEpisode();
        $nurse = $this->userWithRole('nurse');
        $fall = $this->startForm($episode, 'NIC-INDEX.02', $nurse);
        $fm04 = $this->startForm($episode, 'NIC-MR-FM-04', $nurse);

        $this->signAt('09:00', $fall, 'assessment', $nurse);
        $this->signAt('08:30', $fm04, 'assessment', $nurse);
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->actingAs($nurse)->post("/medical-record/forms/{$fm04}/sections/assessment/amend", ['data' => ['chief_complaint' => 'x'], 'reason' => 'تصحيح', 'idempotency_key' => 'am']);

        $timeline = $this->dashboard($episode->file_no, $nurse)['episodes'][0]['timeline'];

        $this->assertSame(['NIC-MR-FM-04', 'NIC-INDEX.02', 'NIC-MR-FM-04'], array_column($timeline, 'form_code'));
        $this->assertSame(['sign', 'sign', 'amend'], array_column($timeline, 'action'));
        $this->assertSame('تصحيح', $timeline[2]['reason']);
        $this->assertSame($nurse->name, $timeline[0]['user_name']);
    }

    public function test_two_admissions_of_the_same_patient_stay_separate(): void
    {
        $nurse = $this->userWithRole('nurse');
        $first = $this->openEpisode($this->makeBooking('surgery', 'P-500-001'));
        $second = $this->openEpisode($this->makeBooking('laser', 'P-501-001'));
        $this->signAt('08:30', $this->startForm($first, 'NIC-MR-FM-04', $nurse), 'assessment', $nurse);

        $firstView = $this->dashboard('P-500-001', $nurse)['episodes'];
        $secondView = $this->dashboard('P-501-001', $nurse)['episodes'];

        $this->assertCount(1, $firstView);
        $this->assertSame($first->id, $firstView[0]['id']);
        $this->assertCount(1, $firstView[0]['timeline']);
        $this->assertSame($second->id, $secondView[0]['id']);
        $this->assertCount(0, $secondView[0]['timeline']);
        $this->assertSame(0, $secondView[0]['progress']['completed']);
    }
}
