<?php

namespace Modules\MedicalRecord\Actions;

use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Enums\SectionStatus;
use Modules\MedicalRecord\Enums\SignatureAction;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Models\FormSection;
use Modules\MedicalRecord\Models\Signature;
use Modules\MedicalRecord\Services\ResponsibilityResolver;

/**
 * FM-08 administrations: the giving nurse records a dose, then a *different*
 * nurse checks it with their own login. Nobody signs on another's behalf.
 * Rows are append-only; each step leaves its own signature row.
 */
class RecordDrugDoseAction
{
    public function __construct(
        private readonly ResponsibilityResolver $responsibilities,
        private readonly ActivityLogService $activityLog,
    ) {}

    public function give(FormInstance $instance, SectionDefinition $definition, string $date, string $time, string $idempotencyKey, User $user): Signature
    {
        return $this->appendStep($instance, $definition, "give:{$idempotencyKey}", $user, function (FormSection $section, array $doses) use ($date, $time, $user) {
            $dose = [
                'id' => (string) Str::ulid(),
                'date' => $date,
                'time' => $time,
                'given_by_id' => $user->id,
                'given_by' => $user->name,
                'given_recorded_at' => now()->toIso8601String(),
                'checked_by_id' => null,
                'checked_by' => null,
                'checked_at' => null,
            ];

            return [[...$doses, $dose], $dose, "إعطاء جرعة {$date} {$time}"];
        });
    }

    public function check(FormInstance $instance, SectionDefinition $definition, string $doseId, string $idempotencyKey, User $user): Signature
    {
        return $this->appendStep($instance, $definition, "check:{$idempotencyKey}", $user, function (FormSection $section, array $doses) use ($doseId, $user) {
            $index = collect($doses)->search(fn (array $dose) => $dose['id'] === $doseId);

            if ($index === false) {
                throw ValidationException::withMessages(['dose' => 'الجرعة غير موجودة.']);
            }
            if ($doses[$index]['checked_by_id'] !== null) {
                throw ValidationException::withMessages(['dose' => 'تم التحقق من هذه الجرعة بالفعل.']);
            }
            if ($doses[$index]['given_by_id'] === $user->id) {
                throw ValidationException::withMessages(['dose' => 'التحقق يجب أن يتم بواسطة ممرض آخر غير من أعطى الجرعة.']);
            }

            $doses[$index] = [...$doses[$index], 'checked_by_id' => $user->id, 'checked_by' => $user->name, 'checked_at' => now()->toIso8601String()];

            return [$doses, $doses[$index], "تحقق من جرعة {$doses[$index]['date']} {$doses[$index]['time']}"];
        });
    }

    /**
     * @param  callable(FormSection, list<array<string, mixed>>): array{0: list<array<string, mixed>>, 1: array<string, mixed>, 2: string}  $step
     */
    private function appendStep(FormInstance $instance, SectionDefinition $definition, string $suffix, User $user, callable $step): Signature
    {
        SaveSectionDraftAction::guardWritable($instance);

        $key = "{$instance->id}:{$definition->key}:{$suffix}";

        if ($existing = Signature::query()->where('idempotency_key', $key)->first()) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($instance, $definition, $key, $user, $step) {
                $section = FormSection::createOrFirst(
                    ['form_instance_id' => $instance->id, 'section_key' => $definition->key],
                    ['status' => SectionStatus::Draft],
                );
                $section = FormSection::query()->whereKey($section->id)->lockForUpdate()->firstOrFail();

                [$doses, $row, $description] = $step($section, $section->data['doses'] ?? []);
                $now = now();

                $section->update([
                    'status' => SectionStatus::Signed,
                    'data' => [...($section->data ?? []), 'doses' => $doses],
                    'data_version' => $section->data_version + 1,
                    'submitted_at' => $now,
                    'submitted_by' => $user->id,
                    'signed_at' => $section->signed_at ?? $now,
                    'signed_by' => $section->signed_by ?? $user->id,
                ]);

                $signature = $section->signatures()->create([
                    'action' => SignatureAction::Sign,
                    'user_id' => $user->id,
                    'user_name' => $user->name,
                    'role_names' => $user->getRoleNames()->implode(','),
                    'responsibility' => $this->responsibilities->signingResponsibility($user, $definition)?->value,
                    'signed_at' => $now,
                    'data_version' => $section->data_version,
                    'data_snapshot' => $row,
                    'reason' => $description,
                    'idempotency_key' => $key,
                ]);

                $this->activityLog->log(
                    action: 'drug_dose_recorded',
                    module: 'medical_record',
                    recordId: $section->id,
                    description: "{$instance->form_code}: {$description} بواسطة {$user->name}",
                );

                return $signature;
            });
        } catch (UniqueConstraintViolationException) {
            return Signature::query()->where('idempotency_key', $key)->firstOrFail();
        }
    }
}
