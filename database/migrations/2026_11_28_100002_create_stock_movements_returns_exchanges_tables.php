<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = ['lens_exchange_items', 'lens_exchanges', 'supplier_return_items', 'supplier_returns', 'stock_movements'];

    public function up(): void
    {
        // A failed earlier run on MySQL (no transactional DDL) can leave these new tables behind unrecorded.
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        $legacy = $this->canConstrain('inventory', 'suppliers', 'users');

        Schema::create('stock_movements', function (Blueprint $table) use ($legacy) {
            $table->engine = 'InnoDB';
            $table->ulid('id')->primary();
            $table->ulid('item_id')->nullable()->index('stock_movements_item_idx');
            $table->string('item_name', 200);
            $table->string('type', 20);
            $table->decimal('qty', 12, 2);
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->string('voucher_no', 40)->nullable();
            $table->nullableUlidMorphs('reference', 'stock_movements_reference_idx');
            $table->string('department', 20)->nullable();
            $table->string('patient_name', 150)->nullable();
            $table->string('file_no', 40)->nullable();
            $table->string('note', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable()->index('stock_movements_user_idx');
            $table->date('moved_at');
            $table->timestamps();

            $table->index(['type', 'moved_at'], 'stock_movements_type_date_idx');

            if ($legacy) {
                $table->foreign('item_id', 'stock_movements_item_fk')->references('id')->on('inventory')->nullOnDelete();
                $table->foreign('created_by', 'stock_movements_user_fk')->references('id')->on('users')->nullOnDelete();
            }
        });

        Schema::create('supplier_returns', function (Blueprint $table) use ($legacy) {
            $table->engine = 'InnoDB';
            $table->ulid('id')->primary();
            $table->string('return_no', 30)->unique();
            $table->ulid('supplier_id')->index('supplier_returns_supplier_idx');
            $table->date('return_date');
            $table->string('reason', 20);
            $table->string('settlement', 10);
            $table->decimal('total', 12, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            if ($legacy) {
                $table->foreign('supplier_id', 'supplier_returns_supplier_fk')->references('id')->on('suppliers');
                $table->foreign('created_by', 'supplier_returns_user_fk')->references('id')->on('users')->nullOnDelete();
            }
        });

        Schema::create('supplier_return_items', function (Blueprint $table) use ($legacy) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignUlid('return_id')->constrained('supplier_returns', 'id', 'supplier_return_items_return_fk')->cascadeOnDelete();
            $table->ulid('item_id')->nullable()->index('supplier_return_items_item_idx');
            $table->string('item_name', 200);
            $table->decimal('qty', 12, 2);
            $table->decimal('unit_cost', 12, 2);
            $table->timestamps();

            if ($legacy) {
                $table->foreign('item_id', 'supplier_return_items_item_fk')->references('id')->on('inventory')->nullOnDelete();
            }
        });

        Schema::create('lens_exchanges', function (Blueprint $table) use ($legacy) {
            $table->engine = 'InnoDB';
            $table->ulid('id')->primary();
            $table->string('exchange_no', 30)->unique();
            $table->ulid('supplier_id')->index('lens_exchanges_party_idx');
            $table->date('exchange_date');
            $table->decimal('out_value', 12, 2)->default(0);
            $table->decimal('in_value', 12, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            if ($legacy) {
                $table->foreign('supplier_id', 'lens_exchanges_party_fk')->references('id')->on('suppliers');
                $table->foreign('created_by', 'lens_exchanges_user_fk')->references('id')->on('users')->nullOnDelete();
            }
        });

        Schema::create('lens_exchange_items', function (Blueprint $table) use ($legacy) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignUlid('exchange_id')->constrained('lens_exchanges', 'id', 'lens_exchange_items_exchange_fk')->cascadeOnDelete();
            $table->ulid('item_id')->nullable()->index('lens_exchange_items_item_idx');
            $table->string('direction', 4);
            $table->string('item_name', 200);
            $table->decimal('qty', 12, 2);
            $table->decimal('unit_cost', 12, 2);
            $table->timestamps();

            if ($legacy) {
                $table->foreign('item_id', 'lens_exchange_items_item_fk')->references('id')->on('inventory')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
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
