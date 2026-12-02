<?php

namespace Modules\Inventory\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Sequential document numbers such as "RT-2026-00001". Call inside a
 * transaction: the last number is read with a row lock.
 */
final class DocumentNumber
{
    /**
     * @param  class-string<Model>  $model
     */
    public static function next(string $model, string $column, string $prefix): string
    {
        $fullPrefix = $prefix.'-'.date('Y').'-';

        $last = $model::query()
            ->where($column, 'like', $fullPrefix.'%')
            ->lockForUpdate()
            ->orderByDesc($column)
            ->value($column);

        $sequence = $last ? ((int) substr($last, -5)) + 1 : 1;

        return $fullPrefix.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }
}
