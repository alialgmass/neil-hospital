<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Accounting\Enums\TreasuryType;
use Modules\Accounting\Http\Requests\Concerns\ValidatesTreasuryAccount;
use Modules\Accounting\Services\TreasuryService;
use Stringable;
use Throwable;

class CreateTreasuryEntry implements Approvable, RequiresPermission, Tool
{
    use AuthorizesTool, InteractsWithApprovals, ValidatesTreasuryAccount;

    public function __construct()
    {
        $this->requireApproval('تسجيل حركة في الخزينة يتطلب موافقة المستخدم.');
    }

    public function permissions(): array
    {
        return ['treasury.write'];
    }

    public function description(): Stringable|string
    {
        return 'Record a manual treasury movement (inflow or outflow). Requires user approval before it runs.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $data = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', array_map(fn (TreasuryType $t) => $t->value, TreasuryType::cases()))],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'beneficiary' => ['nullable', 'string', 'max:255'],
            'account_id' => $this->treasuryAccountRules(),
        ]);

        try {
            $entry = app(TreasuryService::class)->recordManual([
                'type' => $data['type'],
                'description' => $data['description'],
                'amount' => $data['amount'],
                'date' => $data['date'] ?? today()->toDateString(),
                'reference_no' => $data['reference_no'] ?? null,
                'beneficiary' => $data['beneficiary'] ?? null,
                'account_id' => $data['account_id'],
            ]);
        } catch (Throwable $e) {
            return $this->failed($e);
        }

        return json_encode([
            'id' => $entry->id,
            'voucher_number' => $entry->voucherNumber(),
            'type' => $entry->type->label(),
            'amount' => (float) $entry->amount,
            'date' => $entry->date?->toDateString(),
            'description' => $entry->description,
        ], JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->required()->enum(array_map(fn (TreasuryType $t) => $t->value, TreasuryType::cases())),
            'description' => $schema->string()->required(),
            'amount' => $schema->number()->required()->min(0.01),
            'date' => $schema->string()->nullable()->description('Movement date (YYYY-MM-DD). Defaults to today.'),
            'reference_no' => $schema->string()->nullable(),
            'beneficiary' => $schema->string()->nullable(),
            'account_id' => $schema->string()->required()->description('ULID of the postable ledger account the money posts against (contra to cash 1010): receipt = Dr cash / Cr this account, payment = Dr this account / Cr cash. Find it with list_options.'),
        ];
    }
}
