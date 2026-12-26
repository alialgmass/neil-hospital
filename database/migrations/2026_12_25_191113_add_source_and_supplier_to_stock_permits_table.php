<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where the goods of an add permit came from: it decides the account its
 * journal entry credits. Older permits have none and stay unposted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_permits', function (Blueprint $table) {
            $table->string('source', 20)->nullable()->after('type');
            $table->ulid('supplier_id')->nullable()->after('source')->index('stock_permits_supplier_idx');
        });
    }

    public function down(): void
    {
        Schema::table('stock_permits', function (Blueprint $table) {
            $table->dropIndex('stock_permits_supplier_idx');
            $table->dropColumn(['source', 'supplier_id']);
        });
    }
};
