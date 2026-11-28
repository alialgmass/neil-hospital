<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stock lines carry product + lens power/cylinder/axis + lot; issue
     * vouchers carry the patient they were issued for; purchase invoices
     * carry how they were paid. Re-runnable: every column is guarded, since
     * MySQL can't roll back a half-applied ALTER.
     */
    public function up(): void
    {
        $constrainInventory = $this->canConstrain('inventory', 'inventory_products');

        Schema::table('inventory', function (Blueprint $table) use ($constrainInventory) {
            $this->addMissing($table, 'inventory', [
                'product_id' => fn () => $table->ulid('product_id')->nullable()->after('id'),
                'power' => fn () => $table->decimal('power', 5, 2)->nullable()->after('code'),
                'cylinder' => fn () => $table->decimal('cylinder', 5, 2)->nullable()->after('power'),
                'axis' => fn () => $table->unsignedSmallInteger('axis')->nullable()->after('cylinder'),
                'lot_no' => fn () => $table->string('lot_no', 60)->nullable()->after('axis'),
                'barcode' => fn () => $table->string('barcode', 80)->nullable()->after('lot_no'),
            ]);
        });

        // Indexes / keys only once their columns exist (a separate ALTER).
        Schema::table('inventory', function (Blueprint $table) use ($constrainInventory) {
            if (! Schema::hasIndex('inventory', 'inventory_product_power_idx')) {
                $table->index(['product_id', 'power'], 'inventory_product_power_idx');
            }

            if ($constrainInventory && ! $this->hasForeignKey('inventory', 'inventory_product_fk')) {
                $table->foreign('product_id', 'inventory_product_fk')->references('id')->on('inventory_products')->nullOnDelete();
            }
        });

        $constrainPermits = $this->canConstrain('stock_permits', 'doctors', 'insurance_companies');

        Schema::table('stock_permits', function (Blueprint $table) use ($constrainPermits) {
            $this->addMissing($table, 'stock_permits', [
                'patient_name' => fn () => $table->string('patient_name', 150)->nullable()->after('reason'),
                'file_no' => fn () => $table->string('file_no', 40)->nullable()->after('patient_name'),
                'eye' => fn () => $table->string('eye', 4)->nullable()->after('file_no'),
                'doctor_id' => function () use ($table, $constrainPermits) {
                    $table->ulid('doctor_id')->nullable()->index('stock_permits_doctor_idx')->after('eye');

                    if ($constrainPermits) {
                        $table->foreign('doctor_id', 'stock_permits_doctor_fk')->references('id')->on('doctors')->nullOnDelete();
                    }
                },
                'insurance_company_id' => function () use ($table, $constrainPermits) {
                    $table->ulid('insurance_company_id')->nullable()->index('stock_permits_payer_idx')->after('doctor_id');

                    if ($constrainPermits) {
                        $table->foreign('insurance_company_id', 'stock_permits_payer_fk')->references('id')->on('insurance_companies')->nullOnDelete();
                    }
                },
            ]);
        });

        Schema::table('purchase_invoices', function (Blueprint $table) {
            $this->addMissing($table, 'purchase_invoices', [
                'pay_method' => fn () => $table->string('pay_method', 10)->nullable()->after('status'),
                'supplier_invoice_no' => fn () => $table->string('supplier_invoice_no', 60)->nullable()->after('invoice_no'),
            ]);
        });

        Schema::table('purchase_invoice_items', function (Blueprint $table) {
            $this->addMissing($table, 'purchase_invoice_items', [
                'power' => fn () => $table->decimal('power', 5, 2)->nullable()->after('item_name'),
                'cylinder' => fn () => $table->decimal('cylinder', 5, 2)->nullable()->after('power'),
                'axis' => fn () => $table->unsignedSmallInteger('axis')->nullable()->after('cylinder'),
                'lot_no' => fn () => $table->string('lot_no', 60)->nullable()->after('axis'),
            ]);
        });
    }

    public function down(): void
    {
        $this->dropForeignIfPossible('inventory', 'inventory_product_fk');
        $this->dropForeignIfPossible('stock_permits', 'stock_permits_doctor_fk');
        $this->dropForeignIfPossible('stock_permits', 'stock_permits_payer_fk');

        Schema::table('purchase_invoice_items', fn (Blueprint $table) => $table->dropColumn(['power', 'cylinder', 'axis', 'lot_no']));
        Schema::table('purchase_invoices', fn (Blueprint $table) => $table->dropColumn(['pay_method', 'supplier_invoice_no']));
        Schema::table('stock_permits', fn (Blueprint $table) => $table->dropColumn(['patient_name', 'file_no', 'eye', 'doctor_id', 'insurance_company_id']));
        Schema::table('inventory', function (Blueprint $table) {
            $table->dropIndex('inventory_product_power_idx');
            $table->dropColumn(['product_id', 'power', 'cylinder', 'axis', 'lot_no', 'barcode']);
        });
    }

    /**
     * @param  array<string, callable(): mixed>  $columns
     */
    private function addMissing(Blueprint $table, string $tableName, array $columns): void
    {
        foreach ($columns as $column => $add) {
            if (! Schema::hasColumn($tableName, $column)) {
                $add();
            }
        }
    }

    private function hasForeignKey(string $table, string $name): bool
    {
        return collect(Schema::getForeignKeys($table))->contains(fn (array $fk) => $fk['name'] === $name);
    }

    private function dropForeignIfPossible(string $table, string $name): void
    {
        if ($this->canConstrain($table)) {
            if ($this->hasForeignKey($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropForeign($name));
            }
        }
    }

    /**
     * MySQL can only enforce a foreign key when both tables are InnoDB; the
     * imported legacy tables are MyISAM, so those columns get a plain index.
     */
    private function canConstrain(string ...$tables): bool
    {
        if (DB::getDriverName() !== 'mysql') {
            return true;
        }

        foreach ($tables as $table) {
            $engine = DB::table('information_schema.tables')
                ->where('table_schema', DB::getDatabaseName())
                ->where('table_name', $table)
                ->value('engine');

            if ($engine !== null && strcasecmp($engine, 'InnoDB') !== 0) {
                return false;
            }
        }

        return true;
    }
};
