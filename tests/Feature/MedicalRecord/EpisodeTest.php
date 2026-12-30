<?php

namespace Tests\Feature\MedicalRecord;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\MedicalRecord\Models\Episode;
use Tests\TestCase;

class EpisodeTest extends TestCase
{
    use MedicalRecordFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    public function test_admission_office_opens_an_episode_for_a_surgery_booking_with_server_time(): void
    {
        Carbon::setTestNow('2026-12-15 08:00:00');
        $booking = $this->makeBooking('surgery');

        $this->actingAs($this->userWithRole('admission_office'))
            ->post("/medical-record/bookings/{$booking->id}/episode", ['admitted_at' => '2020-01-01 00:00:00'])
            ->assertRedirect();

        $episode = Episode::sole();
        $this->assertSame($booking->id, $episode->booking_id);
        $this->assertSame($booking->file_no, $episode->file_no);
        $this->assertSame('surgery', $episode->dept->value);
        $this->assertSame('open', $episode->status->value);
        $this->assertSame('2026-12-15 08:00:00', $episode->admitted_at->format('Y-m-d H:i:s'));
    }

    public function test_opening_an_episode_twice_keeps_a_single_episode(): void
    {
        $booking = $this->makeBooking('lasik');
        $user = $this->userWithRole('admission_office');

        $this->actingAs($user)->post("/medical-record/bookings/{$booking->id}/episode")->assertRedirect();
        $this->actingAs($user)->post("/medical-record/bookings/{$booking->id}/episode")->assertRedirect();

        $this->assertSame(1, Episode::count());
    }

    public function test_clinic_bookings_cannot_open_an_episode(): void
    {
        $booking = $this->makeBooking('clinic');

        $this->actingAs($this->userWithRole('admission_office'))
            ->post("/medical-record/bookings/{$booking->id}/episode")
            ->assertSessionHasErrors('booking');

        $this->assertSame(0, Episode::count());
    }

    public function test_users_without_the_permission_cannot_open_an_episode(): void
    {
        $booking = $this->makeBooking('surgery');

        $this->actingAs($this->userWithRole('reception'))
            ->post("/medical-record/bookings/{$booking->id}/episode")
            ->assertForbidden();

        $this->assertSame(0, Episode::count());
    }

    public function test_patient_file_lists_episodes_with_every_catalog_form_pending(): void
    {
        $booking = $this->makeBooking('surgery');
        $user = $this->userWithRole('nurse');
        $this->actingAs($this->userWithRole('admission_office'))
            ->post("/medical-record/bookings/{$booking->id}/episode");

        $this->actingAs($user)
            ->get("/booking/patient/{$booking->file_no}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('booking/PatientFile')
                ->has('medical_record.episodes', 1)
                ->where('medical_record.episodes.0.booking_id', $booking->id)
                ->where('medical_record.episodes.0.status', 'open')
                ->where('medical_record.episodes.0.forms', fn ($forms) => collect($forms)->contains(
                    fn ($form) => $form['code'] === 'NIC-MR-FM-04' && $form['status'] === 'pending'
                ))
                ->where('medical_record.can_open', false)
            );
    }

    public function test_patient_file_hides_the_medical_record_from_users_without_view_permission(): void
    {
        $booking = $this->makeBooking('surgery');

        $this->actingAs($this->userWithRole('accountant'))
            ->get("/booking/patient/{$booking->file_no}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('medical_record', null));
    }

    public function test_different_admissions_keep_separate_episodes(): void
    {
        $first = $this->makeBooking('surgery', 'P-300-001');
        $second = $this->makeBooking('laser', 'P-301-001');
        $user = $this->userWithRole('admission_office');

        $this->actingAs($user)->post("/medical-record/bookings/{$first->id}/episode");
        $this->actingAs($user)->post("/medical-record/bookings/{$second->id}/episode");

        $this->assertSame(2, Episode::count());
        $this->assertSame([$first->id, $second->id], Episode::orderBy('file_no')->pluck('booking_id')->all());
    }
}
