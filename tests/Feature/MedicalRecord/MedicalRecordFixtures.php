<?php

namespace Tests\Feature\MedicalRecord;

use App\Models\User;
use Database\Seeders\RolesPermissionsSeeder;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Models\Doctor;
use Modules\MedicalRecord\Actions\OpenEpisodeAction;
use Modules\MedicalRecord\Models\Episode;

/**
 * Shared setup for medical-record feature tests: seeds the real role/permission
 * matrix so tests exercise the default grants, and builds bookings/users.
 */
trait MedicalRecordFixtures
{
    protected function seedRoles(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
    }

    protected function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    protected function doctorUser(bool $isAnesthesiologist = false, string $role = 'doctor'): User
    {
        $user = $this->userWithRole($role);

        Doctor::create([
            'name' => 'د. '.$user->name,
            'user_id' => $user->id,
            'is_active' => true,
            'is_anesthesiologist' => $isAnesthesiologist,
            'fee_type' => 'fixed',
            'fee_value' => 0,
        ]);

        return $user;
    }

    protected function makeBooking(string $dept = 'surgery', string $fileNo = 'P-200-001'): Booking
    {
        return Booking::create([
            'file_no' => $fileNo,
            'patient_name' => 'مريض الملف الطبي',
            'patient_age' => 60,
            'dept' => $dept,
            'visit_date' => today()->toDateString(),
            'price' => 100, 'discount' => 0, 'ins_amount' => 0, 'paid_amount' => 0,
            'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'confirmed',
            'created_by' => User::factory()->create()->id,
        ]);
    }

    /** Opens an episode through the real action, at the current (test) clock. */
    protected function openEpisode(?Booking $booking = null): Episode
    {
        return app(OpenEpisodeAction::class)->execute($booking ?? $this->makeBooking(), $this->userWithRole('admission_office'));
    }

    /**
     * Starts (or reuses) a form instance and returns its id.
     */
    protected function startForm(Episode $episode, string $formCode, User $user): string
    {
        $this->actingAs($user)
            ->post("/medical-record/episodes/{$episode->id}/forms/{$formCode}")
            ->assertRedirect();

        return $episode->formInstances()->where('form_code', $formCode)->latest('sequence_no')->value('id');
    }
}
