<?php

namespace Modules\Accounting\Http\Requests\Concerns;

use Closure;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Models\Account;

/**
 * A manual treasury movement must name the account it posts against:
 * an active, postable leaf account other than the cash account itself.
 */
trait ValidatesTreasuryAccount
{
    /**
     * @return array<int, string|Closure>
     */
    protected function treasuryAccountRules(): array
    {
        return [
            'required',
            'string',
            function (string $attribute, mixed $value, Closure $fail): void {
                $isPostable = Account::whereKey($value)
                    ->where('is_postable', true)
                    ->where('is_active', true)
                    ->where('code', '!=', AccountCode::CASH->value)
                    ->whereDoesntHave('children')
                    ->exists();

                if (! $isPostable) {
                    $fail('الحساب المختار غير صالح للترحيل (يجب أن يكون حساباً فرعياً نشطاً غير حساب الخزينة).');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function treasuryAccountMessages(): array
    {
        return [
            'account_id.required' => 'اختر الحساب الذي سيُرحَّل عليه المبلغ.',
        ];
    }
}
