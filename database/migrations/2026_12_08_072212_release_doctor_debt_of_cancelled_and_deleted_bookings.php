<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Superseded by 2026_12_08_074609_convert_doctor_debt_to_computed: doctor debt
 * is no longer stored, so there is no stored debt of cancelled or deleted
 * bookings left to release. Kept as a no-op so servers that already ran it
 * and servers that did not end in the same state.
 */
return new class extends Migration
{
    public function up(): void
    {
        //
    }

    public function down(): void
    {
        //
    }
};
