<?php

namespace Tests\Unit;

use App\Http\Controllers\WarehouseTransferController;
use App\Models\Hotel;
use App\Models\Inventory;
use App\Models\InventoryCategory;
use App\Models\InventoryWarehouseStock;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryStockService;
use App\Services\PosService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

class InventoryEtalasePosSyncTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUpFixture(): array
    {
        $user = User::first();
        $hotel = Hotel::first() ?? Hotel::create(['name' => 'Test Hotel', 'is_active' => true]);
        $category = InventoryCategory::firstOrCreate(
            ['hotel_id' => $hotel->id, 'name' => 'MAKANAN'],
            ['is_active' => true]
        );

        $etalase = Warehouse::firstOrCreate(
            ['hotel_id' => $hotel->id, 'type' => 'display'],
            ['name' => 'ETALASE', 'is_active' => true]
        );
        $gudang = Warehouse::firstOrCreate(
            ['hotel_id' => $hotel->id, 'type' => 'storage'],
            ['name' => 'GUDANG SIMPANG', 'is_active' => true]
        );

        $inventory = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'FRESTEA TEST SYNC',
            'category_id' => $category->id,
            'stock' => 2, // Intentionally stale/out-of-sync like production screenshot
            'min_stock' => 5,
            'unit' => 'PCS',
            'price_per_unit' => 5000,
            'purchase_price' => 3000,
            'is_active' => true,
        ]);

        InventoryWarehouseStock::create([
            'inventory_id' => $inventory->id,
            'warehouse_id' => $etalase->id,
            'stock' => 65,
        ]);
        InventoryWarehouseStock::create([
            'inventory_id' => $inventory->id,
            'warehouse_id' => $gudang->id,
            'stock' => 20,
        ]);

        if ($user) {
            $this->actingAs($user);
        }
        session(['active_hotel_id' => $hotel->id]);

        return compact('user', 'hotel', 'category', 'etalase', 'gudang', 'inventory');
    }

    public function test_pos_uses_etalase_stock_even_when_inventory_stock_column_is_stale_and_syncs_on_sale(): void
    {
        $fx = $this->setUpFixture();
        $inventory = $fx['inventory'];
        $etalase = $fx['etalase'];
        $gudang = $fx['gudang'];

        $stockService = app(InventoryStockService::class);
        $this->assertSame(65, $stockService->getSellableStock($inventory));

        $posService = app(PosService::class);
        // Create an unpaid POS order (so we can also test cancelOrder stock restoration)
        $order = $posService->createOrder(
            [],
            [['inventory_id' => $inventory->id, 'item_name' => $inventory->name, 'quantity' => 10, 'price_per_unit' => 5000]]
        );

        $etalaseStock = InventoryWarehouseStock::where('inventory_id', $inventory->id)
            ->where('warehouse_id', $etalase->id)->value('stock');
        $gudangStock = InventoryWarehouseStock::where('inventory_id', $inventory->id)
            ->where('warehouse_id', $gudang->id)->value('stock');
        $inventory->refresh();

        $this->assertSame(55, (int) $etalaseStock, 'Etalase stock must decrease from 65 to 55');
        $this->assertSame(20, (int) $gudangStock, 'Gudang storage stock must stay untouched at 20');
        $this->assertSame(75, (int) $inventory->stock, 'inventories.stock must sync to total (55 + 20 = 75)');

        // Cancelling the unpaid order must restore back to Etalase (55 -> 65) and sync total (75 -> 85)
        $posService->cancelOrder($order);
        $etalaseAfterCancel = InventoryWarehouseStock::where('inventory_id', $inventory->id)
            ->where('warehouse_id', $etalase->id)->value('stock');
        $inventory->refresh();

        $this->assertSame(65, (int) $etalaseAfterCancel);
        $this->assertSame(85, (int) $inventory->stock);
    }

    public function test_pos_rejects_sale_when_etalase_is_empty_even_if_gudang_has_stock_until_transferred(): void
    {
        $fx = $this->setUpFixture();
        $inventory = $fx['inventory'];
        $etalase = $fx['etalase'];
        $gudang = $fx['gudang'];

        InventoryWarehouseStock::where('inventory_id', $inventory->id)
            ->where('warehouse_id', $etalase->id)
            ->update(['stock' => 0]);
        app(InventoryStockService::class)->syncInventoryTotalStock($inventory);

        $posService = app(PosService::class);

        $failed = false;
        try {
            $posService->createOrder(
                ['payment_method' => 'cash', 'customer_paid' => 5000],
                [['inventory_id' => $inventory->id, 'item_name' => $inventory->name, 'quantity' => 1, 'price_per_unit' => 5000]]
            );
        } catch (\Exception $e) {
            $failed = true;
            $this->assertStringContainsString('Tersedia di Gudang: 20', $e->getMessage());
        }
        $this->assertTrue($failed, 'POS must reject selling stock that is still in Gudang and not yet moved to Etalase');

        // Transfer 5 pcs from Gudang -> Etalase
        $transferCtrl = app(WarehouseTransferController::class);
        $req = Request::create('/admin/warehouse-transfers', 'POST', [
            'from_warehouse_id' => $gudang->id,
            'to_warehouse_id' => $etalase->id,
            'notes' => 'Ambil untuk kasir',
            'items' => [['inventory_id' => $inventory->id, 'quantity' => 5]],
        ]);
        $req->headers->set('X-Requested-With', 'XMLHttpRequest');
        $req->headers->set('Accept', 'application/json');
        app()->instance('request', $req);

        $transferCtrl->store($req);

        // Now POS can sell 5 pcs from Etalase
        $order = $posService->createOrder(
            ['payment_method' => 'cash', 'customer_paid' => 25000],
            [['inventory_id' => $inventory->id, 'item_name' => $inventory->name, 'quantity' => 5, 'price_per_unit' => 5000]]
        );

        $this->assertNotNull($order->id);
        $this->assertSame(0, (int) InventoryWarehouseStock::where('inventory_id', $inventory->id)->where('warehouse_id', $etalase->id)->value('stock'));
        $this->assertSame(15, (int) InventoryWarehouseStock::where('inventory_id', $inventory->id)->where('warehouse_id', $gudang->id)->value('stock'));
        $this->assertSame(15, (int) $inventory->refresh()->stock);
    }

    public function test_inventory_mutation_adjustment_and_out_sync_etalase_and_total_stock(): void
    {
        $fx = $this->setUpFixture();
        $inventory = $fx['inventory'];
        $etalase = $fx['etalase'];
        $gudang = $fx['gudang'];

        $invCtrl = app(\App\Http\Controllers\InventoryController::class);

        // Adjustment Set on Etalase to 40 -> total must become 40 + 20 = 60
        $reqAdj = Request::create("/admin/inventory/{$inventory->id}/mutation", 'POST', [
            'type' => 'adjustment',
            'warehouse_id' => $etalase->id,
            'quantity' => 40,
            'notes' => 'Stock opname etalase',
        ]);
        $reqAdj->headers->set('X-Requested-With', 'XMLHttpRequest');
        app()->instance('request', $reqAdj);
        $invCtrl->mutation($reqAdj, $inventory);

        $this->assertSame(40, (int) InventoryWarehouseStock::where('inventory_id', $inventory->id)->where('warehouse_id', $etalase->id)->value('stock'));
        $this->assertSame(60, (int) $inventory->refresh()->stock);

        // Stock Out 15 from Gudang -> Gudang becomes 5, total becomes 45
        $reqOut = Request::create("/admin/inventory/{$inventory->id}/mutation", 'POST', [
            'type' => 'out',
            'warehouse_id' => $gudang->id,
            'quantity' => 15,
            'notes' => 'Barang rusak di gudang',
        ]);
        $reqOut->headers->set('X-Requested-With', 'XMLHttpRequest');
        app()->instance('request', $reqOut);
        $invCtrl->mutation($reqOut, $inventory);

        $this->assertSame(5, (int) InventoryWarehouseStock::where('inventory_id', $inventory->id)->where('warehouse_id', $gudang->id)->value('stock'));
        $this->assertSame(45, (int) $inventory->refresh()->stock);
    }

    public function test_inventory_display_auto_sync_reconciles_stale_items_without_migration_or_wipeout(): void
    {
        $fx = $this->setUpFixture();
        $staleInv = $fx['inventory']; // stock = 2, ETALASE = 65, GUDANG = 20 -> should become 85

        // Legacy item whose warehouse row is 0 while inventories.stock is 10 -> MUST NOT be wiped to 0
        $legacyZeroWh = Inventory::create([
            'hotel_id' => $fx['hotel']->id,
            'name' => 'LEGACY ITEM',
            'category_id' => $fx['category']->id,
            'stock' => 10,
            'min_stock' => 2,
            'unit' => 'PCS',
            'price_per_unit' => 5000,
            'purchase_price' => 3000,
            'is_active' => true,
        ]);
        InventoryWarehouseStock::create([
            'inventory_id' => $legacyZeroWh->id,
            'warehouse_id' => $fx['etalase']->id,
            'stock' => 0,
        ]);

        // SEWA category item -> MUST NOT be modified by display auto-sync
        $sewaCat = InventoryCategory::firstOrCreate(
            ['hotel_id' => $fx['hotel']->id, 'name' => 'SEWA'],
            ['is_active' => true]
        );
        $sewaItem = Inventory::create([
            'hotel_id' => $fx['hotel']->id,
            'name' => 'MOTOR RENTAL TEST',
            'category_id' => $sewaCat->id,
            'stock' => 1,
            'min_stock' => 0,
            'unit' => 'UNIT',
            'price_per_unit' => 100000,
            'purchase_price' => 0,
            'is_active' => true,
        ]);
        InventoryWarehouseStock::create([
            'inventory_id' => $sewaItem->id,
            'warehouse_id' => $fx['etalase']->id,
            'stock' => 3,
        ]);

        $invCtrl = app(\App\Http\Controllers\InventoryController::class);
        $invCtrl->show($staleInv);
        $invCtrl->show($legacyZeroWh);
        $invCtrl->show($sewaItem);

        $this->assertSame(85, (int) $staleInv->refresh()->stock);
        $this->assertSame(10, (int) $legacyZeroWh->refresh()->stock);
        $this->assertSame(1, (int) $sewaItem->refresh()->stock);
    }
}
