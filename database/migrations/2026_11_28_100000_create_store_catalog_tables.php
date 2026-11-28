<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Store catalog: categories (with a "has powers" flag for lenses),
     * manufacturers, lens types and the product/model catalog that stock
     * lines (`inventory` rows) belong to.
     */
    public function up(): void
    {
        // A failed earlier run on MySQL (no transactional DDL) can leave these new tables behind unrecorded.
        foreach (['inventory_product_supplier', 'inventory_products', 'lens_types', 'inventory_companies', 'inventory_categories'] as $table) {
            Schema::dropIfExists($table);
        }

        $constrainSuppliers = $this->canConstrain('suppliers');

        Schema::create('inventory_categories', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->ulid('id')->primary();
            $table->string('name', 100)->unique();
            $table->string('icon', 16)->nullable();
            $table->boolean('has_powers')->default(false);
            $table->string('item_category', 20)->default('medical');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('inventory_companies', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->ulid('id')->primary();
            $table->string('code', 12)->unique();
            $table->string('name', 150);
            $table->timestamps();
        });

        Schema::create('lens_types', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->ulid('id')->primary();
            $table->string('name', 60)->unique();
            $table->string('code', 12)->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_products', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->ulid('id')->primary();
            $table->foreignUlid('category_id')->constrained('inventory_categories', 'id', 'inv_products_category_fk');
            $table->foreignUlid('company_id')->nullable()->constrained('inventory_companies', 'id', 'inv_products_company_fk')->nullOnDelete();
            $table->foreignUlid('lens_type_id')->nullable()->constrained('lens_types', 'id', 'inv_products_lens_type_fk')->nullOnDelete();
            $table->string('code', 40)->unique();
            $table->string('name', 200);
            $table->string('generic_name', 200)->nullable();
            $table->string('unit', 20)->nullable();
            $table->decimal('min_quantity', 10, 2)->default(0);
            $table->decimal('a_constant', 6, 2)->nullable();
            $table->boolean('is_toric')->default(false);
            $table->decimal('default_cost', 12, 2)->nullable();
            $table->decimal('default_price', 12, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['category_id', 'company_id'], 'inv_products_cat_co_idx');
        });

        Schema::create('inventory_product_supplier', function (Blueprint $table) use ($constrainSuppliers) {
            $table->engine = 'InnoDB';
            $table->foreignUlid('product_id')->constrained('inventory_products', 'id', 'inv_prod_sup_product_fk')->cascadeOnDelete();
            $table->ulid('supplier_id')->index('inv_prod_sup_supplier_idx');
            $table->primary(['product_id', 'supplier_id']);

            if ($constrainSuppliers) {
                $table->foreign('supplier_id', 'inv_prod_sup_supplier_fk')->references('id')->on('suppliers')->cascadeOnDelete();
            }
        });

        $now = now();

        $categories = [
            ['عدسات', '🔬', true, 'medical'],
            ['قطرات ومراهم', '💧', false, 'medical'],
            ['مستلزمات عمليات', '🩺', false, 'medical'],
            ['أدوية', '💊', false, 'medical'],
            ['حقن', '💉', false, 'medical'],
            ['منظفات ونظافة', '🧽', false, 'cleaning'],
            ['مستلزمات طبية', '🩹', false, 'medical'],
            ['بوفيه وضيافة', '☕', false, 'other'],
            ['مطبوعات وأدوات مكتبية', '🖨️', false, 'office'],
        ];

        DB::table('inventory_categories')->insert(array_map(fn (array $c, int $i) => [
            'id' => (string) Str::ulid(),
            'name' => $c[0],
            'icon' => $c[1],
            'has_powers' => $c[2],
            'item_category' => $c[3],
            'sort_order' => $i,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], $categories, array_keys($categories)));

        DB::table('inventory_companies')->insert([
            'id' => (string) Str::ulid(),
            'code' => 'GEN',
            'name' => 'بدون شركة',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $lensTypes = [['لينة', 'SOFT'], ['صلبة', 'RIG'], ['أيرس كلو', 'IRC'], ['أرتيزان', 'ART'], ['أمريكي', 'USA'], ['لاصقة', 'CL']];

        DB::table('lens_types')->insert(array_map(fn (array $t) => [
            'id' => (string) Str::ulid(),
            'name' => $t[0],
            'code' => $t[1],
            'created_at' => $now,
            'updated_at' => $now,
        ], $lensTypes));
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

    public function down(): void
    {
        Schema::dropIfExists('inventory_product_supplier');
        Schema::dropIfExists('inventory_products');
        Schema::dropIfExists('lens_types');
        Schema::dropIfExists('inventory_companies');
        Schema::dropIfExists('inventory_categories');
    }
};
