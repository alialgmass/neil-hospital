<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Booking\Models\Booking;
use Stringable;

class SearchPatients implements RequiresPermission, Tool
{
    use AuthorizesTool;

    private const LIMIT = 15;

    public function permissions(): array
    {
        return ['booking.view'];
    }

    public function description(): Stringable|string
    {
        return 'Find patients by name, phone, file number or national ID. Returns each matching patient once with their last visit and visit count. Use GetPatientHistory with the file_no for a patient\'s full visit list.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $data = $request->validate([
            'query' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $term = trim($data['query']);

        $matches = Booking::query()
            ->where(function (Builder $query) use ($term): void {
                $query->where('patient_name', 'like', "%{$term}%")
                    ->orWhere('patient_phone', 'like', "%{$term}%")
                    ->orWhere('file_no', 'like', "%{$term}%")
                    ->orWhere('national_id', 'like', "%{$term}%");
            })
            ->latest('visit_date')
            ->latest('created_at')
            ->limit(200)
            ->get(['file_no', 'patient_name', 'patient_phone', 'national_id', 'patient_age', 'visit_date', 'dept']);

        $patients = $matches
            ->groupBy(fn (Booking $booking): string => $booking->national_id ?: $booking->file_no)
            ->map(function ($visits): array {
                /** @var Booking $latest */
                $latest = $visits->first();

                return [
                    'file_no' => $latest->file_no,
                    'patient_name' => $latest->patient_name,
                    'patient_phone' => $latest->patient_phone,
                    'national_id' => $latest->national_id,
                    'age' => $latest->patient_age,
                    'last_visit' => $latest->visit_date?->toDateString(),
                    'last_department' => $latest->dept?->label(),
                    'visits_found' => $visits->count(),
                ];
            })
            ->values();

        return $this->json([
            'query' => $term,
            'total' => $patients->count(),
            'truncated' => $patients->count() > self::LIMIT || $matches->count() === 200,
            'patients' => $patients->take(self::LIMIT)->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->required()->description('Patient name, phone, file number or national ID (at least 2 characters).'),
        ];
    }
}
