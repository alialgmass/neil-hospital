<?php

namespace Modules\MedicalRecord\Services;

use Illuminate\Validation\ValidationException;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\Surgery\Actions\RecordSurgeryReportAction;
use Modules\Surgery\Models\Surgery;
use Modules\Surgery\Repositories\Contracts\SurgeryRepositoryInterface;
use Modules\Surgery\States\InProgressState;

/**
 * What happens to section data between validation and storage:
 *  - derived values (score totals) are computed here, never taken from the client;
 *  - fields owned by an existing model are written to that model through its
 *    own action/repository and removed from the section, so nothing is copied.
 */
class SectionDataPipeline
{
    /** Aldrete items per section: the suffix used by FormFields::aldrete(). */
    private const ALDRETE = [
        'NIC-MR-FM-15.pacu_nursing' => 'arrival',
        'NIC-MR-FM-15.pacu_discharge' => 'discharge',
    ];

    /** Minimum Aldrete total suitable for discharge from PACU. */
    public const ALDRETE_SUITABLE = 9;

    /** Section field → Surgery column, for sections whose data belongs to the Surgery record. */
    private const SURGERY_FIELDS = [
        'NIC-MR-FM-18.report' => ['op_report' => 'op_report', 'complications' => 'complications'],
        'NIC-MR-FM-19.plan' => ['special_remarks' => 'post_op_notes'],
    ];

    public function __construct(
        private readonly SurgeryRepositoryInterface $surgeries,
        private readonly RecordSurgeryReportAction $recordSurgeryReport,
    ) {}

    /**
     * Adds server-computed values, overwriting anything the client sent under those keys.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function derive(FormInstance $instance, SectionDefinition $section, array $data): array
    {
        $suffix = self::ALDRETE[$section->ref($instance->form_code)] ?? null;

        if ($suffix === null) {
            return $data;
        }

        $scores = array_map(fn (string $item) => $data["{$item}_{$suffix}"] ?? null, ['motor', 'abp', 'consciousness', 'spo2', 'respiratory']);
        $complete = ! in_array(null, $scores, true) && ! in_array('', $scores, true);
        $total = $complete ? array_sum(array_map('intval', $scores)) : null;

        return [
            ...$data,
            "aldrete_{$suffix}_total" => $total,
            "aldrete_{$suffix}_suitable" => $total === null ? null : $total >= self::ALDRETE_SUITABLE,
        ];
    }

    /**
     * Removes fields owned by another model.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function strip(FormInstance $instance, SectionDefinition $section, array $data): array
    {
        return array_diff_key($data, $this->surgeryFields($instance, $section));
    }

    /**
     * Writes owned fields to their model, then returns the data without them.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function writeThrough(FormInstance $instance, SectionDefinition $section, array $data): array
    {
        $fields = $this->surgeryFields($instance, $section);

        if ($fields === []) {
            return $data;
        }

        $surgery = $this->surgeryOf($instance)
            ?? throw ValidationException::withMessages(['section' => 'لا يوجد سجل عملية لهذا الحجز. سجّل العملية من شاشة العمليات أولاً.']);

        $values = [];
        foreach ($fields as $field => $column) {
            if (array_key_exists($field, $data)) {
                $values[$column] = $data[$field];
            }
        }

        if ($values !== []) {
            $this->updateSurgery($surgery, $values);
        }

        return $this->strip($instance, $section, $data);
    }

    /**
     * Fills owned fields from their model for display.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function hydrate(FormInstance $instance, SectionDefinition $section, array $data): array
    {
        $fields = $this->surgeryFields($instance, $section);
        $surgery = $fields === [] ? null : $this->surgeryOf($instance);

        if ($surgery === null) {
            return $data;
        }

        foreach ($fields as $field => $column) {
            $data[$field] = $surgery->{$column} ?? ($data[$field] ?? null);
        }

        return $data;
    }

    /**
     * @return array<string, string>
     */
    private function surgeryFields(FormInstance $instance, SectionDefinition $section): array
    {
        return self::SURGERY_FIELDS[$section->ref($instance->form_code)] ?? [];
    }

    private function surgeryOf(FormInstance $instance): ?Surgery
    {
        return Surgery::query()->where('booking_id', $instance->booking_id)->first();
    }

    /**
     * The first operative report goes through the Surgery module's own action
     * (status, end time, OR bed release stay in one place). Later corrections
     * only update the report columns and never move the recorded end time; a
     * surgery that is not in progress is never completed from here.
     *
     * @param  array<string, mixed>  $values
     */
    private function updateSurgery(Surgery $surgery, array $values): void
    {
        if (array_key_exists('op_report', $values) && blank($surgery->op_report) && $surgery->status instanceof InProgressState) {
            $this->recordSurgeryReport->execute($surgery->id, [
                'op_report' => $values['op_report'],
                'complications' => $values['complications'] ?? $surgery->complications,
                'post_op_notes' => $values['post_op_notes'] ?? $surgery->post_op_notes,
            ]);

            return;
        }

        $this->surgeries->update($surgery->id, $values);
    }
}
