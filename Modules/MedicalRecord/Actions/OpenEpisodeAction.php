<?php

namespace Modules\MedicalRecord\Actions;

use App\Enums\Department;
use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Validation\ValidationException;
use Modules\Booking\Models\Booking;
use Modules\MedicalRecord\Enums\EpisodeStatus;
use Modules\MedicalRecord\Models\Episode;

/**
 * Opens the medical file of an admission. Idempotent: one episode per booking,
 * enforced by a unique index; a second call returns the existing episode.
 * The admission time is the server clock at opening — never client supplied.
 */
class OpenEpisodeAction
{
    /** Departments whose bookings are admissions with a medical file. */
    public const ADMISSION_DEPARTMENTS = [Department::Surgery, Department::Lasik, Department::Laser];

    public function __construct(private readonly ActivityLogService $activityLog) {}

    public function execute(Booking $booking, User $user): Episode
    {
        if (! in_array($booking->dept, self::ADMISSION_DEPARTMENTS, true)) {
            throw ValidationException::withMessages([
                'booking' => 'الملف الطبي الداخلي متاح لحجوزات العمليات والليزك والليزر فقط.',
            ]);
        }

        $episode = Episode::createOrFirst(
            ['booking_id' => $booking->id],
            [
                'file_no' => $booking->file_no,
                'dept' => $booking->dept,
                'admitted_at' => now(),
                'status' => EpisodeStatus::Open,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ],
        );

        if ($episode->wasRecentlyCreated) {
            $this->activityLog->log(
                action: 'episode_opened',
                module: 'medical_record',
                recordId: $episode->id,
                description: "فتح ملف طبي للمريض {$booking->patient_name} — {$booking->file_no}",
            );
        }

        return $episode;
    }
}
