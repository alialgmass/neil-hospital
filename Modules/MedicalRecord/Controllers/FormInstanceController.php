<?php

namespace Modules\MedicalRecord\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\MedicalRecord\Actions\CreateFormInstanceAction;
use Modules\MedicalRecord\Catalog\FormCatalog;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Services\FormScreenService;
use Modules\MedicalRecord\Services\ResponsibilityResolver;

class FormInstanceController extends Controller
{
    public function store(Request $request, Episode $episode, string $formCode, CreateFormInstanceAction $createForm, ResponsibilityResolver $responsibilities): RedirectResponse
    {
        $form = FormCatalog::findOrFail($formCode);

        abort_unless($responsibilities->canStart($request->user(), $form), 403, 'غير مصرح لك ببدء هذا النموذج.');

        $instance = $createForm->execute($episode, $form, $request->user());

        return to_route('medical-record.forms.show', $instance);
    }

    public function show(Request $request, FormInstance $formInstance, FormScreenService $screen): Response
    {
        return Inertia::render('medical-record/Form', $screen->props($formInstance, $request->user()));
    }
}
