<?php

namespace App\Ai\Tools;

use App\Enums\Department;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Models\Account;
use Modules\Admin\Enums\SystemModule;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Models\Service;
use Modules\Booking\States\BookingStatus;
use Modules\Doctor\Models\Doctor;
use Modules\Insurance\Enums\CompanyStatus;
use Modules\Insurance\Models\InsuranceCompany;
use Modules\Surgery\Models\OrBed;
use Stringable;

class ListOptions implements Tool
{
    /**
     * @var array<int, string>
     */
    private const TYPES = [
        'departments',
        'services',
        'doctors',
        'insurance_companies',
        'booking_statuses',
        'pay_methods',
        'accounts',
        'beds',
    ];

    public function description(): Stringable|string
    {
        return 'List real, selectable options (departments, services, doctors, insurance companies, booking statuses, pay methods, postable ledger accounts — search by code or name, free operation beds). Use it before AskUserChoice so the popup shows actual values instead of guessed IDs.';
    }

    public function handle(Request $request): Stringable|string
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', self::TYPES)],
            'dept' => ['nullable', 'string', 'in:'.implode(',', array_map(static fn (Department $d): string => $d->value, Department::cases()))],
            'search' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($data['limit'] ?? 25);
        $search = trim((string) ($data['search'] ?? ''));
        $dept = $data['dept'] ?? null;

        $options = match ($data['type']) {
            'departments' => $this->departments($search),
            'services' => $this->services($dept, $search, $limit),
            'doctors' => $this->doctors($dept, $search),
            'insurance_companies' => $this->insuranceCompanies($search, $limit),
            'booking_statuses' => $this->bookingStatuses($search),
            'pay_methods' => $this->payMethods($search),
            'accounts' => $this->accounts($search, $limit),
            'beds' => $this->beds($search),
        };

        $options = $options->values();
        $truncated = $options->count() > $limit;
        $options = $options->take($limit)->values();

        return json_encode([
            'type' => $data['type'],
            'count' => $options->count(),
            'options' => $options->all(),
            'truncated' => $truncated,
        ], JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->required()->enum(self::TYPES)->description('The kind of options to list.'),
            'dept' => $schema->string()->nullable()
                ->enum(array_map(static fn (Department $d): string => $d->value, Department::cases()))
                ->description('Filter services and doctors by department.'),
            'search' => $schema->string()->nullable()->description('Optional name search.'),
            'limit' => $schema->integer()->nullable()->min(1)->max(50)->description('Maximum options to return (default 25).'),
        ];
    }

    /**
     * @return Collection<int, array{value: string, label: string, description: string|null}>
     */
    private function departments(string $search): Collection
    {
        return collect(Department::optionsForEnabledModules())
            ->when($search !== '', fn ($options) => $options->filter(
                fn (array $option): bool => mb_stripos($option['label'], $search) !== false
                    || mb_stripos($option['value'], $search) !== false
            ))
            ->map(fn (array $option): array => [
                'value' => $option['value'],
                'label' => $option['label'],
                'description' => SystemModule::from($option['module'])->label(),
            ]);
    }

    /**
     * @return Collection<int, array{value: string, label: string, description: string|null}>
     */
    private function services(?string $dept, string $search, int $limit): Collection
    {
        $services = Service::query()
            ->active()
            ->when($dept !== null, fn ($query) => $query->forDept($dept))
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name')
            ->limit($limit + 1)
            ->get(['id', 'name', 'dept', 'price']);

        return $services->map(fn (Service $service): array => [
            'value' => $service->id,
            'label' => $service->name,
            'description' => trim(implode(' · ', array_filter([
                Department::tryFrom((string) $service->dept)?->label(),
                number_format((float) $service->price, 2),
            ]))),
        ]);
    }

    /**
     * @return Collection<int, array{value: string, label: string, description: string|null}>
     */
    private function doctors(?string $dept, string $search): Collection
    {
        return Doctor::query()
            ->where('is_active', true)
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name')
            ->get(['id', 'name', 'specialty', 'departments'])
            ->when($dept !== null, fn ($doctors) => $doctors->filter(
                fn (Doctor $doctor): bool => $doctor->worksInDept($dept)
            ))
            ->map(fn (Doctor $doctor): array => [
                'value' => $doctor->id,
                'label' => $doctor->name,
                'description' => $doctor->specialty ?: $this->doctorDepartments($doctor),
            ]);
    }

    /**
     * @return Collection<int, array{value: string, label: string, description: string|null}>
     */
    private function insuranceCompanies(string $search, int $limit): Collection
    {
        return InsuranceCompany::query()
            ->where('status', CompanyStatus::Active->value)
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name')
            ->limit($limit + 1)
            ->get(['id', 'name', 'code'])
            ->map(fn (InsuranceCompany $company): array => [
                'value' => $company->id,
                'label' => $company->name,
                'description' => $company->code,
            ]);
    }

    /**
     * @return Collection<int, array{value: string, label: string, description: string|null}>
     */
    private function bookingStatuses(string $search): Collection
    {
        return collect(BookingStatus::options())
            ->where('visible', true)
            ->when($search !== '', fn ($statuses) => $statuses->filter(
                fn (array $status): bool => mb_stripos($status['label'], $search) !== false
                    || mb_stripos($status['value'], $search) !== false
            ))
            ->map(fn (array $status): array => [
                'value' => $status['value'],
                'label' => $status['label'],
                'description' => null,
            ]);
    }

    /**
     * @return Collection<int, array{value: string, label: string, description: string|null}>
     */
    private function payMethods(string $search): Collection
    {
        return collect(PayMethod::cases())
            ->when($search !== '', fn ($methods) => $methods->filter(
                fn (PayMethod $method): bool => mb_stripos($method->label(), $search) !== false
                    || mb_stripos($method->value, $search) !== false
            ))
            ->map(fn (PayMethod $method): array => [
                'value' => $method->value,
                'label' => $method->label(),
                'description' => null,
            ]);
    }

    /**
     * Beds a surgery / lasik booking can take now.
     *
     * @return Collection<int, array{value: int, label: string, description: string|null}>
     */
    private function beds(string $search): Collection
    {
        return OrBed::free()
            ->with('room')
            ->orderBy('room_id')
            ->orderBy('bed_number')
            ->get()
            ->map(fn (OrBed $bed): array => [
                'value' => $bed->id,
                'label' => "{$bed->room?->name} — سرير {$bed->bed_number}",
                'description' => null,
            ])
            ->when($search !== '', fn ($beds) => $beds->filter(
                fn (array $bed): bool => mb_stripos($bed['label'], $search) !== false
            ));
    }

    private function doctorDepartments(Doctor $doctor): ?string
    {
        if (empty($doctor->departments)) {
            return null;
        }

        $labels = collect($doctor->departments)
            ->map(fn (string $value): string => Department::tryFrom($value)?->label() ?? $value)
            ->implode('، ');

        return $labels !== '' ? $labels : null;
    }

    /**
     * Active, postable leaf accounts (cash 1010 excluded) — the contra
     * account a treasury voucher posts against.
     *
     * @return Collection<int, array{value: string, label: string, description: string|null}>
     */
    private function accounts(string $search, int $limit): Collection
    {
        return Account::query()
            ->where('is_postable', true)
            ->where('is_active', true)
            ->where('code', '!=', AccountCode::CASH->value)
            ->whereDoesntHave('children')
            ->when($search !== '', fn ($query) => $query->where(
                fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('code', 'like', $search.'%')
            ))
            ->orderBy('code')
            ->limit($limit + 1)
            ->get(['id', 'code', 'name'])
            ->map(fn (Account $account): array => [
                'value' => $account->id,
                'label' => "{$account->code} — {$account->name}",
                'description' => null,
            ]);
    }
}
