<?php

namespace Modules\MedicalRecord\Actions;

use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\MedicalRecord\Catalog\FormCatalog;
use Modules\MedicalRecord\Catalog\FormDefinition;
use Modules\MedicalRecord\Enums\EpisodeStatus;
use Modules\MedicalRecord\Enums\FormInstanceStatus;
use Modules\MedicalRecord\Models\Episode;

/**
 * Episode lifecycle: open → discharged → closed, or cancelled.
 * Times are the server clock; closing an incomplete record needs
 * medical_record.manage and a reason; cancelling always needs both.
 */
class ChangeEpisodeStatusAction
{
    public function __construct(private readonly ActivityLogService $activityLog) {}

    public function discharge(Episode $episode, User $user): Episode
    {
        return $this->transition($episode, function (Episode $locked) use ($user) {
            if ($locked->status === EpisodeStatus::Discharged) {
                return null;
            }

            $this->expect($locked, [EpisodeStatus::Open], 'لا يمكن تسجيل الخروج إلا لملف مفتوح.');

            $locked->update(['status' => EpisodeStatus::Discharged, 'discharged_at' => now(), 'updated_by' => $user->id]);

            return 'تسجيل خروج المريض';
        });
    }

    public function close(Episode $episode, User $user, ?string $reason): Episode
    {
        return $this->transition($episode, function (Episode $locked) use ($user, $reason) {
            if ($locked->status === EpisodeStatus::Closed) {
                return null;
            }

            $this->expect($locked, [EpisodeStatus::Discharged], 'يجب تسجيل خروج المريض قبل إغلاق الملف.');

            $missing = $this->missingForms($locked);

            if ($missing !== []) {
                if (! $user->can('medical_record.manage')) {
                    throw new AuthorizationException('يوجد نماذج غير مكتملة؛ الإغلاق يتطلب صلاحية إدارة الملف الطبي.');
                }
                if (blank($reason)) {
                    throw ValidationException::withMessages(['reason' => 'اذكر سبب إغلاق الملف رغم وجود نماذج غير مكتملة: '.implode('، ', $missing)]);
                }
            }

            $locked->update(['status' => EpisodeStatus::Closed, 'close_reason' => $reason, 'updated_by' => $user->id]);

            return $missing === [] ? 'إغلاق الملف الطبي' : 'إغلاق الملف الطبي مع نماذج ناقصة: '.implode('، ', $missing)." — {$reason}";
        });
    }

    public function cancel(Episode $episode, User $user, string $reason): Episode
    {
        return $this->transition($episode, function (Episode $locked) use ($user, $reason) {
            if ($locked->status === EpisodeStatus::Cancelled) {
                return null;
            }

            $this->expect($locked, [EpisodeStatus::Open, EpisodeStatus::Discharged], 'لا يمكن إلغاء ملف مغلق.');

            $locked->update(['status' => EpisodeStatus::Cancelled, 'close_reason' => $reason, 'updated_by' => $user->id]);

            return "إلغاء الملف الطبي — {$reason}";
        });
    }

    /**
     * Required forms without a completed instance.
     *
     * @return list<string>
     */
    public function missingForms(Episode $episode): array
    {
        $completed = $episode->formInstances()
            ->where('status', FormInstanceStatus::Completed)
            ->distinct()
            ->pluck('form_code')
            ->all();

        return collect(FormCatalog::all())
            ->filter(fn (FormDefinition $form) => $form->isFillable() && $form->requiredForClose && ! in_array($form->code, $completed, true))
            ->keys()
            ->values()
            ->all();
    }

    /**
     * @param  callable(Episode): ?string  $change  returns the log description, or null for a no-op
     */
    private function transition(Episode $episode, callable $change): Episode
    {
        return DB::transaction(function () use ($episode, $change) {
            $locked = Episode::query()->whereKey($episode->id)->lockForUpdate()->firstOrFail();
            $description = $change($locked);

            if ($description !== null) {
                $this->activityLog->log(
                    action: "episode_{$locked->status->value}",
                    module: 'medical_record',
                    recordId: $locked->id,
                    description: "{$description} — {$locked->file_no}",
                );
            }

            return $locked;
        });
    }

    /**
     * @param  list<EpisodeStatus>  $allowed
     */
    private function expect(Episode $episode, array $allowed, string $message): void
    {
        if (! in_array($episode->status, $allowed, true)) {
            throw ValidationException::withMessages(['episode' => $message]);
        }
    }
}
