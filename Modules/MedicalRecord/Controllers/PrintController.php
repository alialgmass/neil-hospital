<?php

namespace Modules\MedicalRecord\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\MedicalRecord\Catalog\FormCatalog;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Services\FormScreenService;
use Modules\MedicalRecord\Services\MedicalRecordDashboardService;

/**
 * A4 print: the whole episode (index first, then each started form in catalog
 * order) or a single form. Same data as the screen, read-only.
 */
class PrintController extends Controller
{
    public function episode(Request $request, Episode $episode, FormScreenService $screen, MedicalRecordDashboardService $dashboard): Response
    {
        $episode->load(['formInstances', 'booking']);
        $order = array_flip(array_keys(FormCatalog::all()));

        $forms = $episode->formInstances
            ->reject->isCancelled()
            ->sortBy(fn (FormInstance $instance) => [$order[$instance->form_code] ?? PHP_INT_MAX, $instance->sequence_no])
            ->values()
            ->map(fn (FormInstance $instance) => $screen->props($instance, $request->user()))
            ->all();

        $summary = $dashboard->episodeSummary($episode);

        return Inertia::render('medical-record/Print', [
            'episode' => $this->episodeHeader($episode),
            'index' => collect($summary['forms'])->map(fn (array $form) => [
                'code' => $form['code'],
                'name_ar' => $form['name_ar'],
                'department' => $form['department'],
                'kind' => $form['kind'],
                'status' => $form['status'],
                'copies' => count($form['instances']),
            ])->all(),
            'forms' => $forms,
        ]);
    }

    public function form(Request $request, FormInstance $formInstance, FormScreenService $screen): Response
    {
        return Inertia::render('medical-record/Print', [
            'episode' => $this->episodeHeader($formInstance->episode),
            'index' => [],
            'forms' => [$screen->props($formInstance, $request->user())],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function episodeHeader(Episode $episode): array
    {
        return [
            'id' => $episode->id,
            'file_no' => $episode->file_no,
            'patient_name' => $episode->booking?->patient_name,
            'admitted_at' => $episode->admitted_at?->toIso8601String(),
            'discharged_at' => $episode->discharged_at?->toIso8601String(),
            'status_label' => $episode->status->label(),
        ];
    }
}
