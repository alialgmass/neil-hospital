<?php

namespace Modules\MedicalRecord\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\MedicalRecord\Catalog\FormCatalog;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Enums\EpisodeStatus;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\FormInstance;

/**
 * Manager overview of records still accepting changes. "Overdue" means a
 * timed workflow step whose calculated workflow time has passed without a
 * signature — in started forms, plus the initial nursing assessment, which
 * every admission needs within its first quarter-hour.
 */
class MonitoringService
{
    private const ALWAYS_EXPECTED = ['NIC-MR-FM-04'];

    public function __construct(
        private readonly MedicalRecordWorkflowService $workflow,
        private readonly MedicalRecordDashboardService $dashboard,
    ) {}

    /**
     * Rows ordered so files needing attention come first: most overdue steps,
     * then earliest admission.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        $now = CarbonImmutable::now();

        return Episode::query()
            ->whereIn('status', [EpisodeStatus::Open, EpisodeStatus::Discharged])
            ->with(['booking:id,patient_name,file_no,service_name', 'formInstances.sections.signatures', 'trackingEntries'])
            ->orderBy('admitted_at')
            ->get()
            ->map(function (Episode $episode) use ($now) {
                $summary = $this->dashboard->episodeSummary($episode);

                return [
                    'id' => $episode->id,
                    'file_no' => $episode->file_no,
                    'patient_name' => $episode->booking?->patient_name,
                    'service_name' => $episode->booking?->service_name,
                    'dept' => $episode->dept->value,
                    'dept_label' => $episode->dept->label(),
                    'status' => $episode->status->value,
                    'status_label' => $episode->status->label(),
                    'admitted_at' => $episode->admitted_at?->toIso8601String(),
                    'progress' => $summary['progress'],
                    'missing_signatures' => $summary['missing_signatures'],
                    'overdue' => $this->overdue($episode, $now)->values()->all(),
                ];
            })
            ->sortBy([
                fn (array $a, array $b) => count($b['overdue']) <=> count($a['overdue']),
                fn (array $a, array $b) => strcmp((string) $a['admitted_at'], (string) $b['admitted_at']),
            ])
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, array{label: string, due_at: string, form_instance_id: string|null}>
     */
    private function overdue(Episode $episode, CarbonImmutable $now): Collection
    {
        $instances = $episode->formInstances->reject->isCancelled()->groupBy('form_code');
        $codes = collect($instances->keys())->merge(self::ALWAYS_EXPECTED)->unique();

        return $codes->flatMap(function (string $code) use ($episode, $instances, $now) {
            $form = FormCatalog::find($code);
            /** @var Collection<int, FormInstance> $copies */
            $copies = $instances[$code] ?? collect();
            $signed = $copies->flatMap(fn (FormInstance $i) => $i->sections->filter->isSigned()->pluck('section_key'))->all();

            return collect($form?->sections ?? [])
                ->filter(fn (SectionDefinition $s) => $s->isInWorkflow() && $s->required && ! in_array($s->key, $signed, true))
                ->map(function (SectionDefinition $s) use ($episode, $form, $copies) {
                    $due = $this->workflow->schedule($episode, $s)['workflow_timestamp'];

                    return [
                        'label' => "{$form->code} — {$s->title}",
                        'due_at' => $due,
                        'form_instance_id' => $copies->first()?->id,
                    ];
                })
                ->filter(fn (array $item) => $item['due_at'] !== null && $item['due_at']->lessThan($now))
                ->map(fn (array $item) => [...$item, 'due_at' => $item['due_at']->toIso8601String()]);
        });
    }
}
