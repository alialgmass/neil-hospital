<?php

namespace Modules\MedicalRecord\Services;

use BackedEnum;
use Modules\MedicalRecord\Models\FormInstance;

/**
 * Read-only values that forms display from the records that already own them
 * (Booking, ClinicSheet, MedicalExamination, Surgery). They are never copied
 * into section data — the form shows the source, so nothing is duplicated.
 */
class SourceReferenceService
{
    /**
     * @return array<string, string|int|null>
     */
    public function for(FormInstance $instance): array
    {
        $episode = $instance->episode;
        $booking = $episode->booking?->loadMissing(['clinicSheet', 'medicalExamination', 'surgery.surgeon:id,name']);
        $clinic = $booking?->clinicSheet;
        $exam = $booking?->medicalExamination;
        $surgery = $booking?->surgery;

        return [
            'patient_age' => $booking?->patient_age,
            'operation' => $surgery?->procedure ?? $booking?->service_name,
            'procedure' => $surgery?->procedure ?? $booking?->service_name,
            'surgeon' => $surgery?->surgeon?->name,
            'eye' => $this->text($surgery?->eye),
            'operation_eye' => $this->text($surgery?->eye),
            'anaesthesia' => $this->text($surgery?->anaesthesia),
            'anesthesia_type' => $this->text($surgery?->anaesthesia),
            'surgery_times' => $surgery?->started_at
                ? trim($surgery->started_at->format('Y-m-d H:i').' → '.($surgery->ended_at?->format('H:i') ?? ''))
                : null,
            'admitted_at' => $episode->admitted_at?->format('Y-m-d H:i'),
            'discharged_at' => $episode->discharged_at?->format('Y-m-d H:i'),
            'clinic_allergies' => $this->text($exam?->allergies ?? $clinic?->allergies_specify ?? $clinic?->allergies_status),
            'clinic_medications' => $this->text($clinic?->current_medications ?? $exam?->previous_eye_medications),
            'exam_history' => $this->text($exam?->history_notes ?? $exam?->chief_complaint ?? $clinic?->chief_complaint),
            'lab_results' => null,
        ];
    }

    private function text(mixed $value): ?string
    {
        return match (true) {
            $value === null, $value === '', $value === [] => null,
            $value instanceof BackedEnum => method_exists($value, 'label') ? $value->label() : (string) $value->value,
            is_array($value) => implode('، ', array_map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE), $value)),
            default => (string) $value,
        };
    }
}
