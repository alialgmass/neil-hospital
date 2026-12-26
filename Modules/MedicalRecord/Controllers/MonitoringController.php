<?php

namespace Modules\MedicalRecord\Controllers;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;
use Modules\MedicalRecord\Services\MonitoringService;

class MonitoringController extends Controller
{
    public function index(MonitoringService $monitoring): Response
    {
        return Inertia::render('medical-record/Monitoring', [
            'episodes' => $monitoring->rows(),
        ]);
    }
}
