<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Add item_type ('produk', 'ops', 'ops_gudang') to inventories
        if (!Schema::hasColumn('inventories', 'item_type')) {
            Schema::table('inventories', function (Blueprint $table) {
                $table->string('item_type', 30)->default('produk')->after('category_id')->index();
            });
        }

        // 2. Add stock_before & stock_after to inventory_mutations for transparent ops history
        Schema::table('inventory_mutations', function (Blueprint $table) {
            if (!Schema::hasColumn('inventory_mutations', 'stock_before')) {
                $table->integer('stock_before')->nullable()->after('quantity');
            }
            if (!Schema::hasColumn('inventory_mutations', 'stock_after')) {
                $table->integer('stock_after')->nullable()->after('stock_before');
            }
        });

        // 3. Add category ('produk', 'ops', 'ops_gudang') to purchases & make supplier_id nullable
        if (!Schema::hasColumn('purchases', 'category')) {
            Schema::table('purchases', function (Blueprint $table) {
                $table->string('category', 30)->default('produk')->after('supplier_id')->index();
            });
        }

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $fkExists = DB::selectOne("
                SELECT CONSTRAINT_NAME
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'purchases'
                  AND COLUMN_NAME = 'supplier_id'
                  AND REFERENCED_TABLE_NAME IS NOT NULL
                LIMIT 1
            ");

            if ($fkExists) {
                DB::statement("ALTER TABLE `purchases` DROP FOREIGN KEY `{$fkExists->CONSTRAINT_NAME}`");
            }

            DB::statement('ALTER TABLE `purchases` MODIFY `supplier_id` BIGINT UNSIGNED NULL');
            DB::statement('ALTER TABLE `purchases` ADD CONSTRAINT `purchases_supplier_id_foreign` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers`(`id`) ON DELETE SET NULL');
        } else {
            Schema::table('purchases', function (Blueprint $table) {
                $table->unsignedBigInteger('supplier_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('inventories', 'item_type')) {
            Schema::table('inventories', function (Blueprint $table) {
                $table->dropIndex(['item_type']);
                $table->dropColumn('item_type');
            });
        }

        Schema::table('inventory_mutations', function (Blueprint $table) {
            $cols = [];
            if (Schema::hasColumn('inventory_mutations', 'stock_before')) {
                $cols[] = 'stock_before';
            }
            if (Schema::hasColumn('inventory_mutations', 'stock_after')) {
                $cols[] = 'stock_after';
            }
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        if (Schema::hasColumn('purchases', 'category')) {
            Schema::table('purchases', function (Blueprint $table) {
                $table->dropIndex(['category']);
                $table->dropColumn('category');
            });
        }
    }
};
