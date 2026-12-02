<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Synchronize inventories.stock with the sum of inventory_warehouse_stocks.stock
     * for all items that already track stock per warehouse/etalase.
     */
    public function up(): void
    {
        $totals = DB::table('inventory_warehouse_stocks')
            ->select('inventory_id', DB::raw('SUM(stock) as total_stock'))
            ->groupBy('inventory_id')
            ->get();

        foreach ($totals as $row) {
            DB::table('inventories')
                ->where('id', $row->inventory_id)
                ->update(['stock' => max(0, (int) $row->total_stock)]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // One-way data reconciliation; no destructive rollback needed.
    }
};
