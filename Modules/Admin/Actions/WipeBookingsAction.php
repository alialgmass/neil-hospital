<?php

namespace Modules\Admin\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Admin\Models\ActivityLog;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\BookingService;
use Modules\Clinic\Models\ClinicSheet;
use Modules\Clinic\Models\MedicalExamination;
use Modules\Doctor\Models\BookingDoctorDelegation;
use Modules\Doctor\Models\DoctorEntitlement;
use Modules\Insurance\Models\InsuranceClaim;
use Modules\Inventory\Enums\PermitType;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\StockPermit;
use Modules\Inventory\Models\StockPermitItem;
use Modules\Labs\Models\DiagnosticResult;
use Modules\Surgery\Models\Surgery;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class WipeBookingsAction
{
    /**
     * Delete all bookings and all associated clinical, financial, and media reflections.
     */
    public function execute(): int
    {
        return DB::transaction(function () {
            $totalBookings = Booking::count();

            $bookingIds = Booking::pluck('id')->all();
            // Remove accounting children before the booking cleanup. This
            // also clears accounting-only history when there are no bookings.
            DB::table('journal_entries')->delete();
            DB::table('treasury_entries')->delete();
            DB::table('doctor_debt_settlements')->delete();
            DB::table('monthly_settlements')->delete();
            DB::table('accounting_alignment_log')->delete();
            DB::table('dr_payments')->delete();
            DB::table('insurance_claims')->delete();
            // Insurance collection audit trail, approvals and day closures.
            // Checked up front: most tables here are MyISAM, so failing on a
            // missing log table would leave a half-wiped database.
            $logConnection = (new ActivityLog)->getConnectionName();
            $hasActivityLog = Schema::connection($logConnection)->hasTable('activity_logs');
            if ($hasActivityLog) {
                ActivityLog::query()->where('module', 'insurance_collection')->delete();
            }
            foreach (['insurance_audit_logs', 'insurance_collection_approvals', 'insurance_collection_closures', 'patient_cash_entries'] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                }
            }
            // Purchases (returns are cancelled invoices) and supplier payments.
            DB::table('supplier_payments')->delete();
            DB::table('purchase_invoice_items')->delete();
            DB::table('purchase_invoices')->delete();
            DB::table('suppliers')->update(['balance' => 0]);
            // Item sales invoices post to the ledger, so they go with it.
            DB::table('item_sales_invoice_items')->delete();
            DB::table('item_sales_invoices')->delete();
            $this->deleteStockIssuePermits();
            // Reset running balances: accounts (ledgers) and doctor debt.
            DB::table('accounts')->update(['balance' => 0]);
            DB::table('doctors')->update(['doctor_debt_balance' => 0]);
            DB::table('fixed_assets')->update(['accumulated_depreciation' => 0]);

            // 1. Spatie Media Library files associated with Booking and related clinical models
            $modelTypes = [
                Booking::class,
                ClinicSheet::class,
                MedicalExamination::class,
                DiagnosticResult::class,
                Surgery::class,
            ];

            Media::query()
                ->whereIn('model_type', $modelTypes)
                ->get()
                ->each(function (Media $media) {
                    try {
                        $media->delete();
                    } catch (\Throwable $e) {
                        Log::warning("Failed to delete media ID {$media->id}: ".$e->getMessage());
                    }
                });

            // Clinical rows are cleared whole, not by booking id: MyISAM ignores
            // cascades, so rows orphaned by earlier booking deletions remain.

            // 2. Doctor delegations
            BookingDoctorDelegation::query()->delete();

            // 3. Doctor entitlements
            DoctorEntitlement::query()->delete();

            // 4. Insurance claims
            InsuranceClaim::query()->delete();

            // 5. Surgeries
            Surgery::query()->delete();

            // 6. Diagnostic results
            DiagnosticResult::query()->delete();

            // 7. Medical examinations
            MedicalExamination::query()->delete();

            // 8. Clinic sheets
            ClinicSheet::query()->delete();

            // 9. Booking services
            BookingService::query()->delete();

            // 10. Activity logs for bookings (own SQLite connection: chunk the
            // id list to stay under SQLite's bound-parameter limit).
            if ($hasActivityLog) {
                ActivityLog::query()->where('module', 'booking')->delete();
                foreach (array_chunk($bookingIds, 500) as $chunk) {
                    ActivityLog::query()->whereIn('record_id', $chunk)->delete();
                }
            }

            // 11. Delete all bookings
            Booking::query()->delete();

            return $totalBookings;
        });
    }

    /**
     * Delete stock issue vouchers with their lines and movement-log rows.
     *
     * Stock-take settlements (ADJ-) and on-hand quantities are kept. Children
     * go first and explicitly because MyISAM does not cascade.
     */
    private function deleteStockIssuePermits(): void
    {
        $permits = fn () => StockPermit::query()
            ->where('type', PermitType::Out)
            ->where('permit_no', 'not like', 'ADJ-%');

        StockMovement::query()
            ->where('reference_type', (new StockPermit)->getMorphClass())
            ->whereIn('reference_id', $permits()->select('id'))
            ->delete();
        StockPermitItem::query()->whereIn('permit_id', $permits()->select('id'))->delete();
        $permits()->delete();
    }
}
