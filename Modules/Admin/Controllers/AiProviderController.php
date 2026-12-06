<?php

namespace Modules\Admin\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Admin\Http\Requests\StoreAiProviderRequest;
use Modules\Admin\Http\Requests\UpdateAiProviderRequest;
use Modules\Admin\Models\AiProvider;
use Modules\Admin\Services\AiProviderService;

class AiProviderController extends Controller
{
    public function __construct(
        private readonly AiProviderService $service,
    ) {}

    public function index(): Response
    {
        $providers = AiProvider::query()
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->map(fn (AiProvider $provider): array => [
                'id' => $provider->id,
                'name' => $provider->name,
                'driver' => $provider->driver,
                'driver_label' => AiProviderService::DRIVERS[$provider->driver] ?? $provider->driver,
                'model' => $provider->model,
                'base_url' => $provider->base_url,
                'is_active' => $provider->is_active,
                'has_api_key' => filled($provider->api_key),
                'api_key_hint' => $provider->maskedApiKey(),
            ])
            ->all();

        return Inertia::render('settings/Ai', [
            'providers' => $providers,
            'drivers' => collect(AiProviderService::DRIVERS)
                ->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])
                ->values()
                ->all(),
            'hasActiveProvider' => $this->service->active() !== null,
        ]);
    }

    public function store(StoreAiProviderRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $provider = AiProvider::create([
            ...$data,
            'is_active' => false,
        ]);

        if ($request->boolean('is_active') || $this->service->active() === null) {
            $this->service->activate($provider);
        }

        return back()->with('success', 'تمت إضافة مزوّد الذكاء الاصطناعي بنجاح.');
    }

    public function update(UpdateAiProviderRequest $request, AiProvider $aiProvider): RedirectResponse
    {
        $data = $request->validated();

        if (blank($data['api_key'] ?? null)) {
            unset($data['api_key']);
        }

        $wantsActive = $request->boolean('is_active');

        unset($data['is_active']);

        $aiProvider->update($data);

        if ($wantsActive) {
            $this->service->activate($aiProvider);
        } elseif ($aiProvider->is_active) {
            $aiProvider->forceFill(['is_active' => false])->save();
        }

        return back()->with('success', 'تم تحديث مزوّد الذكاء الاصطناعي.');
    }

    public function destroy(AiProvider $aiProvider): RedirectResponse
    {
        $aiProvider->delete();

        return back()->with('success', 'تم حذف مزوّد الذكاء الاصطناعي.');
    }

    public function activate(AiProvider $aiProvider): RedirectResponse
    {
        $this->service->activate($aiProvider);

        return back()->with('success', 'تم تنشيط مزوّد الذكاء الاصطناعي.');
    }
}
