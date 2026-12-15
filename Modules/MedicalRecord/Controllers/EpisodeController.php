<?php

namespace Modules\MedicalRecord\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\Booking\Models\Booking;
use Modules\MedicalRecord\Actions\OpenEpisodeAction;

class EpisodeController extends Controller
{
    public function store(Request $request, Booking $booking, OpenEpisodeAction $openEpisode): RedirectResponse
    {
        $openEpisode->execute($booking, $request->user());

        return back()->with('success', 'تم فتح الملف الطبي.');
    }
}
