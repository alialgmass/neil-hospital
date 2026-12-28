<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;
use Modules\Admin\Services\PublicProfileService;

class LandingController extends Controller
{
    public function __invoke(PublicProfileService $publicProfile): Response
    {
        return Inertia::render('Welcome', [
            'contact' => $publicProfile->contact(),
            'services' => $publicProfile->services(),
            'seo' => $publicProfile->seo(),
        ]);
    }
}
