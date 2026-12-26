<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rewrites doctors.dept_fees entries saved in the legacy {type, value} shape
 * (historical seeder) to the {fee_type, fee_value} shape the fee strategy and
 * the doctors screen read, so an explicit clinic fee of 0 shows and stays 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('doctors')->whereNotNull('dept_fees')->orderBy('id')->each(function (object $doctor): void {
            $deptFees = json_decode((string) $doctor->dept_fees, true);

            if (! is_array($deptFees)) {
                return;
            }

            $changed = false;

            foreach ($deptFees as $dept => $entry) {
                if (! is_array($entry) || (! array_key_exists('type', $entry) && ! array_key_exists('value', $entry))) {
                    continue;
                }

                $deptFees[$dept] = [
                    'fee_type' => $entry['fee_type'] ?? $entry['type'] ?? null,
                    'fee_value' => $entry['fee_value'] ?? $entry['value'] ?? 0,
                ];
                $changed = true;
            }

            if ($changed) {
                DB::table('doctors')->where('id', $doctor->id)->update(['dept_fees' => json_encode($deptFees)]);
            }
        });
    }

    public function down(): void
    {
        // Data normalisation only; the new shape is the one the app reads.
    }
};
