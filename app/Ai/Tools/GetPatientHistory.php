<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Concerns\PresentsBookings;
use App\Ai\Tools\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Stringable;

class GetPatientHistory implements RequiresPermission, Tool
{
    use AuthorizesTool, PresentsBookings;

    private const LIMIT = 30;

    public function permissions(): array
    {
        return ['booking.view'];
    }

    public function description(): Stringable|string
    {
        return 'Return one patient\'s visit history (newest first) by file number, national ID or exact phone: department, service, doctor, status and — if the user may see prices — amounts paid and remaining, plus totals.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $data = $request->validate([
            'file_no' => ['nullable', 'string', 'max:50'],
            'national_id' => ['nullable', 'string', 'max:30'],
            'phone' => ['nullable', 'string', 'max:30'],
        ]);

        if (blank($data['file_no'] ?? null) && blank($data['national_id'] ?? null) && blank($data['phone'] ?? null)) {
            return $this->error('حدد رقم الملف أو الرقم القومي أو رقم الهاتف. استخدم SearchPatients للبحث بالاسم.');
        }

        // Each booking has its own file number, so a patient's visits are
        // linked by national ID — or, when the file has none, by the same
        // name and phone.
        $nationalId = $data['national_id'] ?? null;
        $phone = $data['phone'] ?? null;
        $name = null;

        if (filled($data['file_no'] ?? null)) {
            $anchor = Booking::query()->where('file_no', $data['file_no'])->first(['national_id', 'patient_phone', 'patient_name']);

            $nationalId ??= $anchor?->national_id;

            if (blank($nationalId) && filled($anchor?->patient_phone)) {
                $phone = $anchor->patient_phone;
                $name = $anchor->patient_name;
            }
        }

        $query = Booking::query()
            ->where(function ($query) use ($data, $nationalId, $phone, $name): void {
                $query->when(filled($nationalId), fn ($q) => $q->orWhere('national_id', $nationalId))
                    ->when(filled($data['file_no'] ?? null), fn ($q) => $q->orWhere('file_no', $data['file_no']))
                    ->when(filled($phone), fn ($q) => $q->orWhere(fn ($q) => $q->where('patient_phone', $phone)
                        ->when($name !== null, fn ($q) => $q->where('patient_name', $name))));
            });

        $total = (clone $query)->count();

        if ($total === 0) {
            return $this->error('لم يتم العثور على المريض.');
        }

        $withAmounts = $this->canSeePrices();

        $visits = (clone $query)
            ->with('doctor:id,name')
            ->latest('visit_date')
            ->latest('created_at')
            ->limit(self::LIMIT)
            ->get();

        /** @var Booking $latest */
        $latest = $visits->first();

        $result = [
            'patient' => [
                'patient_name' => $latest->patient_name,
                'file_no' => $latest->file_no,
                'national_id' => $latest->national_id,
                'phone' => $latest->patient_phone,
                'age' => $latest->patient_age,
            ],
            'total_visits' => $total,
            'truncated' => $total > $visits->count(),
            'visits' => $visits->map(fn (Booking $booking): array => $this->bookingRow($booking, $withAmounts))->all(),
        ];

        if ($withAmounts) {
            // Cancelled visits carry no money.
            $totals = (clone $query)->toBase()
                ->where('status', '!=', CancelledState::$name)
                ->selectRaw('SUM(price) as price, SUM(discount) as discount, SUM(ins_amount) as ins_amount, SUM(paid_amount) as paid')
                ->first();

            $result['totals'] = [
                'price' => (float) $totals->price,
                'discount' => (float) $totals->discount,
                'ins_amount' => (float) $totals->ins_amount,
                'paid_amount' => (float) $totals->paid,
            ];
        }

        return $this->json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'file_no' => $schema->string()->nullable()->description('Patient file number.'),
            'national_id' => $schema->string()->nullable()->description('Patient national ID.'),
            'phone' => $schema->string()->nullable()->description('Exact patient phone number.'),
        ];
    }
}
