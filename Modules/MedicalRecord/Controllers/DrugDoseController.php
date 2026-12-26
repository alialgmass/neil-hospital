<?php

namespace Modules\MedicalRecord\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\MedicalRecord\Actions\RecordDrugDoseAction;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Services\ResponsibilityResolver;

/**
 * FM-08 drug administrations (give, then independent check).
 */
class DrugDoseController extends Controller
{
    public function store(Request $request, FormInstance $formInstance, RecordDrugDoseAction $doses, ResponsibilityResolver $responsibilities): RedirectResponse
    {
        $section = $this->authorizedSection($request, $formInstance, $responsibilities);

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'idempotency_key' => ['required', 'string', 'max:40'],
        ]);

        $doses->give($formInstance, $section, $validated['date'], $validated['time'], $validated['idempotency_key'], $request->user());

        return back()->with('success', 'تم تسجيل إعطاء الجرعة — بانتظار تحقق ممرض آخر.');
    }

    public function check(Request $request, FormInstance $formInstance, string $dose, RecordDrugDoseAction $doses, ResponsibilityResolver $responsibilities): RedirectResponse
    {
        $section = $this->authorizedSection($request, $formInstance, $responsibilities);

        $validated = $request->validate(['idempotency_key' => ['required', 'string', 'max:40']]);

        $doses->check($formInstance, $section, $dose, $validated['idempotency_key'], $request->user());

        return back()->with('success', 'تم التحقق من الجرعة.');
    }

    private function authorizedSection(Request $request, FormInstance $formInstance, ResponsibilityResolver $responsibilities): SectionDefinition
    {
        $section = $formInstance->definition()->section('administration');

        abort_if($section === null || ! $section->appendOnly, 404);
        abort_unless($responsibilities->canWrite($request->user(), $section, $formInstance), 403, 'تسجيل إعطاء الأدوية للتمريض فقط.');

        return $section;
    }
}
