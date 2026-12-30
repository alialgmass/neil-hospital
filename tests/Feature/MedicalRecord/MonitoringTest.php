<?php

namespace Tests\Feature\MedicalRecord;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Ticket 21 — managers monitor open records with missing / overdue signatures.
 */
class MonitoringTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->withoutVite();
    }

    public function test_it_requires_the_manage_permission(): void
    {
        $this->actingAs($this->userWithRole('nurse'))->get('/medical-record/monitoring')->assertForbidden();
    }

    public function test_open_episodes_show_missing_and_overdue_signatures(): void
    {
        Carbon::setTestNow('2026-12-15 08:00:00');
        $late = $this->openEpisode($this->makeBooking('surgery', 'P-610-001'));
        $onTime = $this->openEpisode($this->makeBooking('laser', 'P-611-001'));
        $nurse = $this->userWithRole('nurse');
        $this->startForm($late, 'NIC-MR-FM-10', $nurse);

        Carbon::setTestNow('2026-12-15 08:10:00');
        $fm04 = $this->startForm($onTime, 'NIC-MR-FM-04', $nurse);
        $this->actingAs($nurse)->post("/medical-record/forms/{$fm04}/sections/assessment/sign", ['data' => [], 'idempotency_key' => 's']);

        $closed = $this->openEpisode($this->makeBooking('lasik', 'P-612-001'));
        $closed->update(['status' => 'cancelled']);

        Carbon::setTestNow('2026-12-15 09:00:00');
        $manager = $this->userWithRole('admin');

        $rows = null;
        $this->actingAs($manager)->get('/medical-record/monitoring')
            ->assertInertia(function ($page) use (&$rows) {
                $page->component('medical-record/Monitoring');
                $rows = collect($page->toArray()['props']['episodes'])->keyBy('file_no');
            });

        $this->assertCount(2, $rows);
        $this->assertFalse($rows->has('P-612-001'));

        $lateRow = $rows['P-610-001'];
        $this->assertSame('مريض الملف الطبي', $lateRow['patient_name']);
        $this->assertContains('NIC-MR-FM-04 — التقييم المبدئي التمريضي', array_column($lateRow['overdue'], 'label'));
        $this->assertSame(2, collect($lateRow['missing_signatures'])->sum('count'));

        $this->assertSame([], $rows['P-611-001']['overdue']);
    }

    public function test_rows_show_the_department_link_started_forms_and_list_overdue_files_first(): void
    {
        Carbon::setTestNow('2026-12-15 08:00:00');
        $onTime = $this->openEpisode($this->makeBooking('laser', 'P-620-001'));
        $nurse = $this->userWithRole('nurse');
        $fm04 = $this->startForm($onTime, 'NIC-MR-FM-04', $nurse);
        $this->actingAs($nurse)->post("/medical-record/forms/{$fm04}/sections/assessment/sign", ['data' => [], 'idempotency_key' => 'k']);

        Carbon::setTestNow('2026-12-15 08:05:00');
        $late = $this->openEpisode($this->makeBooking('surgery', 'P-621-001'));
        $fm10 = $this->startForm($late, 'NIC-MR-FM-10', $nurse);

        Carbon::setTestNow('2026-12-15 10:00:00');
        $rows = null;
        $this->actingAs($this->userWithRole('admin'))->get('/medical-record/monitoring')
            ->assertInertia(function ($page) use (&$rows) {
                $rows = collect($page->toArray()['props']['episodes']);
            });

        $this->assertSame(['P-621-001', 'P-620-001'], $rows->pluck('file_no')->all(), 'the file with overdue steps comes first, even though it was admitted later');

        $lateRow = $rows->firstWhere('file_no', 'P-621-001');
        $this->assertSame('surgery', $lateRow['dept']);
        $this->assertSame('العمليات', $lateRow['dept_label']);
        $this->assertSame('open', $lateRow['status']);

        $overdue = collect($lateRow['overdue'])->keyBy('label');
        $this->assertNull($overdue['NIC-MR-FM-04 — التقييم المبدئي التمريضي']['form_instance_id'], 'a form not yet started has nothing to link to');
        $this->assertSame($fm10, $overdue->first(fn ($item) => str_starts_with($item['label'], 'NIC-MR-FM-10'))['form_instance_id'] ?? null);
    }
}
