<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/** Public marketing page that presents the system to hospitals. */
class HmsLandingController extends Controller
{
    private const SEO = [
        'ar' => [
            'title' => 'HMS | نظام إدارة المستشفيات',
            'description' => 'منصة واحدة لإدارة المرضى والمواعيد والأقسام الطبية والتأمين والمخزون والحسابات. اطلب عرضًا مباشرًا.',
        ],
        'en' => [
            'title' => 'HMS | Hospital Management System',
            'description' => 'One platform for patients, appointments, clinical departments, insurance, inventory and accounting. Book a live demo.',
        ],
    ];

    public function __invoke(string $locale = 'ar'): Response
    {
        return Inertia::render('hms/Landing', [
            'locale' => $locale,
            'seo' => [
                ...self::SEO[$locale],
                'locale' => $locale,
                'alternates' => [
                    'ar' => route('hms.show'),
                    'en' => route('hms.show', 'en'),
                ],
            ],
        ]);
    }
}
