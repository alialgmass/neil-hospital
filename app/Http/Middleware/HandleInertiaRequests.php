<?php

namespace App\Http\Middleware;

use App\Enums\Department;
use App\Services\AlertService;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Modules\Admin\Enums\SystemModule;
use Modules\Admin\Models\Setting;
use Modules\Booking\States\BookingStatus;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
            ],
            // All permission names assigned to the authenticated user.
            // The '*' sentinel is added for super-admin / admin role to grant all access.
            'permissions' => $user
                ? $this->resolvePermissions($user)
                : [],
            'canUseAssistant' => (bool) $user?->can('assistant.use'),
            'canManageAiSettings' => (bool) $user?->can('settings.manage'),
            // Hospital-wide settings surfaced to every Vue page.
            'settings' => [
                'hospital_name' => Setting::getValue('hospital_name', config('app.name', 'مستشفى النور')),
                'hospital_specialty' => Setting::getValue('hospital_specialty', 'طب وجراحة العيون'),
                'hospital_logo_url' => Setting::logoUrl(),
            ],
            // Alerts for notification bell
            'alerts' => $user ? (new AlertService)->getAlerts() : [],
            'alert_count' => $user ? (new AlertService)->getAlertCount() : 0,
            // Global on/off switches for whole system modules, managed from Settings.
            'moduleStatus' => SystemModule::statuses(),
            // Single source of truth for the department pickers on the booking
            // and doctors screens — already filtered to enabled modules.
            'departments' => Department::optionsForEnabledModules(),
            // Global on/off switches per booking status. Hidden statuses are
            // removed from booking listings, filters, and status pickers.
            'bookingStatusVisibility' => BookingStatus::visibilityMap(),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'warning' => $request->session()->get('warning'),
                'info' => $request->session()->get('info'),
                'created_id' => $request->session()->get('created_id'),
            ],
        ];
    }

    private function resolvePermissions($user): array
    {
        if (! method_exists($user, 'getAllPermissions')) {
            return [];
        }

        if ($user->hasRole('admin')) {
            return ['*'];
        }

        return $user->getAllPermissions()->pluck('name')->all();
    }
}
