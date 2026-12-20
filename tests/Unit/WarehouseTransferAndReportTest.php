<?php

namespace Tests\Unit;

use App\Http\Controllers\DailyReportController;
use App\Http\Controllers\WarehouseTransferController;
use App\Models\Hotel;
use App\Models\Inventory;
use App\Models\InventoryWarehouseStock;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseTransfer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WarehouseTransferAndReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function authenticateForHotel(): array
    {
        $hotel = Hotel::firstOrFail();
        $user = User::firstOrFail();
        $this->actingAs($user);
        session(['active_hotel_id' => $hotel->id]);

        return [$hotel, $user];
    }

    public function test_daily_report_excludes_purchase_orders_and_warehouse_transfers(): void
    {
        [$hotel, $user] = $this->authenticateForHotel();

        $supplier = Supplier::first() ?? Supplier::create([
            'hotel_id' => $hotel->id,
            'name' => 'TEST SUPPLIER RESTOCK',
        ]);

        $etalase = Warehouse::withoutGlobalScopes()->create([
            'hotel_id' => $hotel->id,
            'name' => 'TEST ETALASE REPORT',
            'type' => 'display',
            'is_active' => true,
        ]);

        $reportDate = now()->format('Y-m-d');
        Purchase::create([
            'hotel_id' => $hotel->id,
            'supplier_id' => $supplier->id,
            'user_id' => $user->id,
            'warehouse_id' => $etalase->id,
            'purchase_date' => now()->subHours(2),
            'status' => 'received',
            'total_amount' => 123456,
            'purchase_number' => 'PO-TEST-' . uniqid(),
        ]);

        $controller = app(DailyReportController::class);
        $method = new \ReflectionMethod($controller, 'buildReportData');
        $method->setAccessible(true);

        $data = $method->invoke($controller, $hotel->id, now()->subDay(), now()->addHour());

        foreach ($data['rows'] as $row) {
            $this->assertStringNotContainsString(
                'Pembelian:',
                (string) ($row['keterangan'] ?? ''),
                'Purchase orders must not appear in daily report rows.'
            );
        }
        $this->assertEquals(0, (float) $data['totals']['beli']);
    }

    public function test_multi_item_warehouse_transfer_moves_stock_without_creating_transactions(): void
    {
        [$hotel] = $this->authenticateForHotel();

        $storage = Warehouse::withoutGlobalScopes()->create([
            'hotel_id' => $hotel->id,
            'name' => 'TEST GUDANG STORAGE',
            'type' => 'storage',
            'is_active' => true,
        ]);
        $etalase = Warehouse::withoutGlobalScopes()->create([
            'hotel_id' => $hotel->id,
            'name' => 'TEST ETALASE DISPLAY',
            'type' => 'display',
            'is_active' => true,
        ]);

        $itemA = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'TEST MIE TRANSFER ' . uniqid(),
            'category' => 'Food',
            'stock' => 30,
            'min_stock' => 5,
            'unit' => 'pcs',
            'purchase_price' => 3000,
            'selling_price' => 5000,
        ]);
        $itemB = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'TEST AQUA TRANSFER ' . uniqid(),
            'category' => 'Beverage',
            'stock' => 20,
            'min_stock' => 5,
            'unit' => 'pcs',
            'purchase_price' => 2500,
            'selling_price' => 4000,
        ]);

        InventoryWarehouseStock::create(['inventory_id' => $itemA->id, 'warehouse_id' => $storage->id, 'stock' => 20]);
        InventoryWarehouseStock::create(['inventory_id' => $itemA->id, 'warehouse_id' => $etalase->id, 'stock' => 10]);
        InventoryWarehouseStock::create(['inventory_id' => $itemB->id, 'warehouse_id' => $storage->id, 'stock' => 15]);
        InventoryWarehouseStock::create(['inventory_id' => $itemB->id, 'warehouse_id' => $etalase->id, 'stock' => 5]);

        $txCountBefore = Transaction::withoutGlobalScopes()->count();

        $request = Request::create('/admin/warehouse-transfers', 'POST', [
            'from_warehouse_id' => $storage->id,
            'to_warehouse_id' => $etalase->id,
            'notes' => 'Ambil stok ke etalase',
            'items' => [
                ['inventory_id' => $itemA->id, 'quantity' => 5],
                ['inventory_id' => $itemA->id, 'quantity' => 3], // duplicate should aggregate to 8
                ['inventory_id' => $itemB->id, 'quantity' => 4],
            ],
        ]);
        $request->headers->set('Accept', 'application/json');

        $response = app(WarehouseTransferController::class)->store($request);
        $this->assertEquals(302, $response->getStatusCode());
        $this->assertNull(session('error'), 'Unexpected transfer error: ' . session('error'));

        // Stocks updated accurately
        $this->assertEquals(12, InventoryWarehouseStock::where('inventory_id', $itemA->id)->where('warehouse_id', $storage->id)->value('stock'));
        $this->assertEquals(18, InventoryWarehouseStock::where('inventory_id', $itemA->id)->where('warehouse_id', $etalase->id)->value('stock'));
        $this->assertEquals(11, InventoryWarehouseStock::where('inventory_id', $itemB->id)->where('warehouse_id', $storage->id)->value('stock'));
        $this->assertEquals(9, InventoryWarehouseStock::where('inventory_id', $itemB->id)->where('warehouse_id', $etalase->id)->value('stock'));

        // Same-branch total stock unchanged
        $this->assertEquals(30, $itemA->fresh()->stock);
        $this->assertEquals(20, $itemB->fresh()->stock);

        // Transfer recorded with 2 aggregated items and ZERO financial transactions created
        $transfer = WarehouseTransfer::with('items')->latest('id')->first();
        $this->assertEquals('Ambil stok ke etalase', $transfer->notes);
        $this->assertCount(2, $transfer->items);
        $this->assertEquals($txCountBefore, Transaction::withoutGlobalScopes()->count());
    }

    public function test_transfer_from_empty_storage_warehouse_does_not_clone_inventory_stock(): void
    {
        [$hotel] = $this->authenticateForHotel();

        $emptyStorage = Warehouse::withoutGlobalScopes()->create([
            'hotel_id' => $hotel->id,
            'name' => 'TEST EMPTY STORAGE',
            'type' => 'storage',
            'is_active' => true,
        ]);
        $etalase = Warehouse::withoutGlobalScopes()->create([
            'hotel_id' => $hotel->id,
            'name' => 'TEST ETALASE ONLY',
            'type' => 'display',
            'is_active' => true,
        ]);

        $item = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'TEST ITEM ETALASE ONLY ' . uniqid(),
            'category' => 'Beverage',
            'stock' => 25,
            'min_stock' => 5,
            'unit' => 'pcs',
            'purchase_price' => 2000,
            'selling_price' => 4000,
        ]);
        // Only ETALASE has stock; emptyStorage has NO row in inventory_warehouse_stocks
        InventoryWarehouseStock::create(['inventory_id' => $item->id, 'warehouse_id' => $etalase->id, 'stock' => 25]);

        $request = Request::create('/admin/warehouse-transfers', 'POST', [
            'from_warehouse_id' => $emptyStorage->id,
            'to_warehouse_id' => $etalase->id,
            'items' => [
                ['inventory_id' => $item->id, 'quantity' => 5],
            ],
        ]);
        $request->headers->set('Accept', 'application/json');

        $response = app(WarehouseTransferController::class)->store($request);
        $this->assertEquals(302, $response->getStatusCode());
        $this->assertNotNull(session('error'));
        $this->assertStringContainsString('tidak mencukupi', (string) session('error'));

        // Etalase stock must remain 25 (not inflated to 30)
        $this->assertEquals(25, InventoryWarehouseStock::where('inventory_id', $item->id)->where('warehouse_id', $etalase->id)->value('stock'));
    }
}
