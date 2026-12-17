<?php

namespace Modules\MedicalRecord\Controllers;

use App\Http\Controllers\Controller;
use App\Services\ActivityLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\MedicalRecord\Actions\SaveSectionDraftAction;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Services\ResponsibilityResolver;

/**
 * Scans of paper the patient signed (consents). Stored in the booking's
 * existing medical archive ("archive-files"), tagged with the form instance,
 * so the archive stays the single place for patient documents.
 */
class PaperScanController extends Controller
{
    private const ALLOWED_MIMES = 'pdf,jpg,jpeg,png,tif,tiff,webp';

    private const MAX_FILE_KB = 20480;

    public function store(Request $request, FormInstance $formInstance, ResponsibilityResolver $responsibilities, ActivityLogService $activityLog): RedirectResponse
    {
        $form = $formInstance->definition();

        abort_unless($form->acceptsPaperScan(), 404);
        abort_unless($responsibilities->canStart($request->user(), $form), 403, 'غير مصرح لك بإرفاق مستندات لهذا النموذج.');
        SaveSectionDraftAction::guardWritable($formInstance);

        $request->validate([
            'file' => ['required', 'file', 'max:'.self::MAX_FILE_KB, 'mimes:'.self::ALLOWED_MIMES],
        ]);

        $media = $formInstance->booking
            ->addMediaFromRequest('file')
            ->withCustomProperties([
                'medical_form_instance_id' => $formInstance->id,
                'form_code' => $formInstance->form_code,
                'uploaded_by' => $request->user()->id,
            ])
            ->toMediaCollection('archive-files');

        $activityLog->log(
            action: 'paper_scan_attached',
            module: 'medical_record',
            recordId: $formInstance->id,
            description: "إرفاق نسخة ورقية موقعة لنموذج {$formInstance->form_code}: {$media->file_name}",
        );

        return back()->with('success', 'تم إرفاق النسخة الورقية الموقعة.');
    }
}
