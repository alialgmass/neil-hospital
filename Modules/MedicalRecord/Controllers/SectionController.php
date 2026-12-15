<?php

namespace Modules\MedicalRecord\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Modules\MedicalRecord\Actions\AmendSectionAction;
use Modules\MedicalRecord\Actions\RecordWorkflowOverrideAction;
use Modules\MedicalRecord\Actions\SaveSectionDraftAction;
use Modules\MedicalRecord\Actions\SignSectionAction;
use Modules\MedicalRecord\Http\Requests\AmendSectionRequest;
use Modules\MedicalRecord\Http\Requests\SectionRequest;
use Modules\MedicalRecord\Http\Requests\WorkflowOverrideRequest;
use Modules\MedicalRecord\Models\FormInstance;

class SectionController extends Controller
{
    public function update(SectionRequest $request, FormInstance $formInstance, string $sectionKey, SaveSectionDraftAction $saveDraft): RedirectResponse
    {
        $saveDraft->execute($formInstance, $request->sectionDefinition(), $request->sectionData(), $request->user());

        return back()->with('success', 'تم حفظ المسودة.');
    }

    public function sign(SectionRequest $request, FormInstance $formInstance, string $sectionKey, SignSectionAction $signSection): RedirectResponse
    {
        $signSection->execute(
            $formInstance,
            $request->sectionDefinition(),
            $request->sectionData(),
            $request->validated('idempotency_key'),
            $request->user(),
        );

        return back()->with('success', 'تم التوقيع.');
    }

    public function amend(AmendSectionRequest $request, FormInstance $formInstance, string $sectionKey, AmendSectionAction $amendSection): RedirectResponse
    {
        $amendSection->execute(
            $formInstance,
            $request->sectionDefinition(),
            $request->sectionData(),
            $request->validated('reason'),
            $request->validated('idempotency_key'),
            $request->user(),
        );

        return back()->with('success', 'تم تسجيل التصحيح مع الاحتفاظ بالنسخة الأصلية.');
    }

    public function override(WorkflowOverrideRequest $request, FormInstance $formInstance, string $sectionKey, RecordWorkflowOverrideAction $recordOverride): RedirectResponse
    {
        $recordOverride->execute(
            $formInstance,
            $request->sectionDefinition(),
            $request->validated('reason'),
            $request->validated('idempotency_key'),
            $request->user(),
        );

        return back()->with('success', 'تم تسجيل تجاوز تسلسل سير العمل.');
    }
}
