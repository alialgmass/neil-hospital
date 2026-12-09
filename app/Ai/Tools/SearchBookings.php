<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Concerns\PresentsBookings;
use App\Ai\Tools\Contracts\RequiresPermission;
use App\Enums\Department;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\BookingStatus;
use Modules\Booking\States\CancelledState;
use Stringable;

class SearchBookings implements RequiresPermission, Tool
{
    use AuthorizesTool, PresentsBookings;

    private const DEFAULT_LIMIT = 25;

    private const MAX_LIMIT = 50;

    public function permissions(): array
    {
        return ['booking.view'];
    }

    public function description(): Stringable|string
    {
        return 'Search bookings with any combination of filters (date range, department, doctor, status, payment status, payment method, insurance company, free text on patient name / phone / file number / service). '
            .'Returns the total match count, money totals (if the user may see prices) and the newest matching rows. Defaults to the current month when no dates are given.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'dept' => ['nullable', 'string', 'in:'.implode(',', $this->departments())],
            'doctor_id' => ['nullable', 'string'],
            'status' => ['nullable', 'string', 'in:'.implode(',', BookingStatus::visibleStatusNames())],
            'pay_status' => ['nullable', 'string', 'in:'.implode(',', array_column(PayStatus::cases(), 'value'))],
            'pay_method' => ['nullable', 'string', 'in:'.implode(',', array_column(PayMethod::cases(), 'value'))],
            'ins_company_id' => ['nullable', 'string'],
            'text' => ['nullable', 'string', 'max:100'],
            'include_cancelled' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ]);

        $from = $data['from'] ?? today()->startOfMonth()->toDateString();
        $to = $data['to'] ?? today()->toDateString();
        $limit = (int) ($data['limit'] ?? self::DEFAULT_LIMIT);
        $text = trim((string) ($data['text'] ?? ''));

        $query = Booking::query()
            // Half-open range: index-friendly, and still matches a date
            // stored with a time part.
            ->where('visit_date', '>=', $from)
            ->where('visit_date', '<', Carbon::parse($to)->addDay()->toDateString())
            ->when($data['dept'] ?? null, fn (Builder $q, string $v) => $q->where('dept', $v))
            ->when($data['doctor_id'] ?? null, fn (Builder $q, string $v) => $q->where('doctor_id', $v))
            ->when($data['pay_status'] ?? null, fn (Builder $q, string $v) => $q->where('pay_status', $v))
            ->when($data['pay_method'] ?? null, fn (Builder $q, string $v) => $q->where('pay_method', $v))
            ->when($data['ins_company_id'] ?? null, fn (Builder $q, string $v) => $q->where('ins_company_id', $v))
            ->when($data['status'] ?? null,
                fn (Builder $q, string $v) => $q->where('status', $v),
                fn (Builder $q) => ($data['include_cancelled'] ?? false) ? $q : $q->where('status', '!=', CancelledState::$name))
            ->when($text !== '', fn (Builder $q) => $q->where(function (Builder $q) use ($text): void {
                $q->where('patient_name', 'like', "%{$text}%")
                    ->orWhere('patient_phone', 'like', "%{$text}%")
                    ->orWhere('file_no', 'like', "%{$text}%")
                    ->orWhere('service_name', 'like', "%{$text}%");
            }));

        $withAmounts = $this->canSeePrices();

        $aggregate = (clone $query)->toBase()
            ->selectRaw('COUNT(*) as total, SUM(price) as price, SUM(discount) as discount, SUM(ins_amount) as ins_amount, SUM(paid_amount) as paid')
            ->first();

        $total = (int) $aggregate->total;

        $rows = (clone $query)
            ->with('doctor:id,name')
            ->latest('visit_date')
            ->latest('created_at')
            ->limit($limit)
            ->get();

        $result = [
            'period' => ['from' => $from, 'to' => $to],
            'total' => $total,
            'truncated' => $total > $rows->count(),
            'bookings' => $rows->map(fn (Booking $booking): array => $this->bookingRow($booking, $withAmounts))->all(),
        ];

        if ($withAmounts) {
            $price = (float) $aggregate->price;
            $discount = (float) $aggregate->discount;
            $insAmount = (float) $aggregate->ins_amount;
            $paid = (float) $aggregate->paid;

            $result['totals'] = [
                'price' => $price,
                'discount' => $discount,
                'ins_amount' => $insAmount,
                'paid_amount' => $paid,
                'remaining' => round(max(0.0, $price - $discount - $insAmount - $paid), 2),
            ];
        }

        return $this->json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->nullable()->description('Start visit date (YYYY-MM-DD). Defaults to the first day of the current month.'),
            'to' => $schema->string()->nullable()->description('End visit date (YYYY-MM-DD). Defaults to today.'),
            'dept' => $schema->string()->nullable()->enum($this->departments()),
            'doctor_id' => $schema->string()->nullable()->description('Doctor ULID (from ListOptions type=doctors).'),
            'status' => $schema->string()->nullable()->enum(BookingStatus::visibleStatusNames()),
            'pay_status' => $schema->string()->nullable()->enum(array_column(PayStatus::cases(), 'value')),
            'pay_method' => $schema->string()->nullable()->enum(array_column(PayMethod::cases(), 'value')),
            'ins_company_id' => $schema->string()->nullable()->description('Insurance company ULID (from ListOptions type=insurance_companies).'),
            'text' => $schema->string()->nullable()->description('Free text matched against patient name, phone, file number and service name.'),
            'include_cancelled' => $schema->boolean()->nullable()->description('Include cancelled bookings (excluded by default unless status=cancelled).'),
            'limit' => $schema->integer()->nullable()->min(1)->max(self::MAX_LIMIT)->description('Rows to return (default 25).'),
        ];
    }

    /**
     * @return list<string>
     */
    private function departments(): array
    {
        return array_map(fn (Department $department): string => $department->value, Department::cases());
    }
}
