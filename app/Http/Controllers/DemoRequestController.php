<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDemoRequestRequest;
use App\Models\DemoRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

class DemoRequestController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/DemoRequests', [
            'requests' => DemoRequest::query()->latest('id')->paginate(25)->through(
                fn (DemoRequest $demoRequest): array => [
                    ...$demoRequest->only(['id', 'full_name', 'organization_name', 'job_title', 'phone', 'email', 'message']),
                    'intent' => $demoRequest->intent->label(),
                    'organization_type' => $demoRequest->organization_type->label(),
                    'created_at' => $demoRequest->created_at->format('Y-m-d H:i'),
                ],
            ),
        ]);
    }

    public function store(StoreDemoRequestRequest $request): RedirectResponse
    {
        DemoRequest::create(Arr::except($request->validated(), 'website'));

        return back();
    }
}
