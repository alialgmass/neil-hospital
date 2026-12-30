<?php

namespace Tests\Feature\MedicalRecord;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use LogicException;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\TrackingEntry;
use Tests\TestCase;

/**
 * Ticket 18 — FM-27 custody of the paper file: append-only, server time.
 */
class FileTrackingTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    private Episode $episode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->episode = $this->openEpisode();
    }

    private function payload(array $overrides = []): array
    {
        return [
            'from_location' => 'القسم الداخلي',
            'to_location' => 'العمليات',
            'delivered_by_name' => 'ن. سارة',
            'received_by_name' => 'ن. منى',
            'page_count' => 18,
            'idempotency_key' => 't-1',
            'moved_at' => '2020-01-01 00:00:00',
            ...$overrides,
        ];
    }

    public function test_a_transfer_is_recorded_with_server_time_once(): void
    {
        Carbon::setTestNow('2026-12-15 09:40:00');
        $nurse = $this->userWithRole('nurse');

        $this->actingAs($nurse)->post("/medical-record/episodes/{$this->episode->id}/tracking", $this->payload())->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($nurse)->post("/medical-record/episodes/{$this->episode->id}/tracking", $this->payload())->assertRedirect()->assertSessionHasNoErrors();

        $entry = TrackingEntry::sole();
        $this->assertSame('2026-12-15 09:40:00', $entry->moved_at->format('Y-m-d H:i:s'));
        $this->assertSame('العمليات', $entry->to_location);
        $this->assertSame(18, $entry->page_count);
        $this->assertSame($nurse->id, $entry->created_by);
    }

    public function test_users_without_the_permission_cannot_record_transfers(): void
    {
        $this->actingAs($this->userWithRole('reception'))
            ->post("/medical-record/episodes/{$this->episode->id}/tracking", $this->payload())
            ->assertForbidden();
    }

    public function test_from_to_and_both_names_are_required(): void
    {
        $this->actingAs($this->userWithRole('nurse'))
            ->post("/medical-record/episodes/{$this->episode->id}/tracking", $this->payload(['to_location' => '', 'received_by_name' => '']))
            ->assertSessionHasErrors(['to_location', 'received_by_name']);
    }

    public function test_tracking_rows_cannot_be_edited_or_deleted(): void
    {
        $this->actingAs($this->userWithRole('nurse'))->post("/medical-record/episodes/{$this->episode->id}/tracking", $this->payload());
        $entry = TrackingEntry::sole();

        $this->expectException(LogicException::class);
        $entry->update(['to_location' => 'مكان آخر']);
    }

    public function test_transfers_appear_in_the_episode_timeline(): void
    {
        $nurse = $this->userWithRole('nurse');
        $this->actingAs($nurse)->post("/medical-record/episodes/{$this->episode->id}/tracking", $this->payload());

        $this->actingAs($nurse)->get("/booking/patient/{$this->episode->file_no}")
            ->assertInertia(fn ($page) => $page
                ->where('medical_record.episodes.0.timeline.0.type', 'tracking')
                ->where('medical_record.episodes.0.can_track', true));
    }
}
