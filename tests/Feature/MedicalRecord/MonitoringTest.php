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
}
