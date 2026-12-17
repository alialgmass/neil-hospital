<?php

namespace Modules\MedicalRecord\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\Booking\Models\Booking;
use Modules\MedicalRecord\Actions\ChangeEpisodeStatusAction;
use Modules\MedicalRecord\Actions\OpenEpisodeAction;
use Modules\MedicalRecord\Actions\RecordFileTransferAction;
use Modules\MedicalRecord\Models\Episode;

class EpisodeController extends Controller
{
    public function store(Request $request, Booking $booking, OpenEpisodeAction $openEpisode): RedirectResponse
    {
        $openEpisode->execute($booking, $request->user());

        return back()->with('success', 'تم فتح الملف الطبي.');
    }

    public function discharge(Request $request, Episode $episode, ChangeEpisodeStatusAction $lifecycle): RedirectResponse
    {
        abort_unless($request->user()->canAny(['medical_record.discharge.write', 'medical_record.manage']), 403);

        $lifecycle->discharge($episode, $request->user());

        return back()->with('success', 'تم تسجيل خروج المريض.');
    }

    public function close(Request $request, Episode $episode, ChangeEpisodeStatusAction $lifecycle): RedirectResponse
    {
        abort_unless($request->user()->canAny(['medical_record.discharge.write', 'medical_record.manage']), 403);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        $lifecycle->close($episode, $request->user(), $validated['reason'] ?? null);

        return back()->with('success', 'تم إغلاق الملف الطبي.');
    }

    public function cancel(Request $request, Episode $episode, ChangeEpisodeStatusAction $lifecycle): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        $lifecycle->cancel($episode, $request->user(), $validated['reason']);

        return back()->with('success', 'تم إلغاء الملف الطبي.');
    }

    public function track(Request $request, Episode $episode, RecordFileTransferAction $recordTransfer): RedirectResponse
    {
        $validated = $request->validate([
            'from_location' => ['required', 'string', 'max:150'],
            'to_location' => ['required', 'string', 'max:150'],
            'delivered_by_name' => ['required', 'string', 'max:150'],
            'received_by_name' => ['required', 'string', 'max:150'],
            'page_count' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'max:40'],
        ]);

        $recordTransfer->execute($episode, collect($validated)->except('idempotency_key')->all(), $validated['idempotency_key'], $request->user());

        return back()->with('success', 'تم تسجيل نقل الملف.');
    }
}
