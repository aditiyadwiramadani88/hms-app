<?php

namespace Tests\Unit;

use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OpsInventoryController;
use App\Http\Controllers\PurchaseController;
use App\Models\Hotel;
use App\Models\Inventory;
use App\Models\InventoryMutation;
use App\Models\InventoryWarehouseStock;
use App\Models\Purchase;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Http\Controllers\WarehouseTransferController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OpsInventoryAndPurchaseTest extends TestCase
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

    private function authSetup(): array
    {
        $hotel = Hotel::firstOrFail();
        setPermissionsTeamId($hotel->id);
        $user = User::whereHas('roles', fn ($q) => $q->whereIn('name', ['Admin', 'Super Admin']))->first()
            ?? User::firstOrFail();
        $this->actingAs($user);
        session(['active_hotel_id' => $hotel->id]);

        return [$hotel, $user];
    }

    public function test_quick_store_creates_typed_items_and_produk_only_excludes_ops(): void
    {
        [$hotel] = $this->authSetup();
        $controller = app(InventoryController::class);

        $opsRes = $controller->quickStore(Request::create('/admin/api/inventory/quick-store', 'POST', [
            'name' => 'TISU PIKET TEST ' . uniqid(),
            'item_type' => Inventory::TYPE_OPS,
            'unit' => 'pack',
            'purchase_price' => 12000,
        ]));
        $this->assertEquals(201, $opsRes->getStatusCode());
        $opsId = $opsRes->getData(true)['item']['id'];

        $cleanRes = $controller->quickStore(Request::create('/admin/api/inventory/quick-store', 'POST', [
            'name' => 'SAPU IJUK TEST ' . uniqid(),
            'item_type' => Inventory::TYPE_OPS_GUDANG,
            'unit' => 'pcs',
            'purchase_price' => 25000,
        ]));
        $this->assertEquals(201, $cleanRes->getStatusCode());
        $cleanId = $cleanRes->getData(true)['item']['id'];

        $produkRes = $controller->quickStore(Request::create('/admin/api/inventory/quick-store', 'POST', [
            'name' => 'KOPI PRODUK TEST ' . uniqid(),
            'item_type' => Inventory::TYPE_PRODUK,
            'unit' => 'pcs',
            'purchase_price' => 3000,
            'price_per_unit' => 6000,
        ]));
        $this->assertEquals(201, $produkRes->getStatusCode());
        $produkId = $produkRes->getData(true)['item']['id'];

        // POS produkOnly() must include produk and exclude ops & ops_gudang
        $produkIds = Inventory::where('hotel_id', $hotel->id)->produkOnly()->pluck('id')->all();
        $this->assertContains($produkId, $produkIds);
        $this->assertNotContains($opsId, $produkIds);
        $this->assertNotContains($cleanId, $produkIds);

        // Purchase searchInventory filters by category
        $searchOps = app(PurchaseController::class)->searchInventory(Request::create('/admin/api/inventory/search', 'GET', [
            'category' => 'ops',
            'term' => 'TISU PIKET TEST',
        ]));
        $opsSearchIds = collect($searchOps->getData(true))->pluck('id')->all();
        $this->assertContains($opsId, $opsSearchIds);
        $this->assertNotContains($produkId, $opsSearchIds);
    }

    public function test_purchase_without_supplier_for_ops_adds_stock_and_records_mutation(): void
    {
        [$hotel] = $this->authSetup();

        $opsItem = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'PLASTIK SAMPAH OPS ' . uniqid(),
            'item_type' => Inventory::TYPE_OPS,
            'category' => 'supply',
            'stock' => 5,
            'min_stock' => 2,
            'unit' => 'pack',
            'purchase_price' => 10000,
            'price_per_unit' => 0,
            'is_active' => true,
        ]);

        $txBefore = Transaction::withoutGlobalScopes()->count();

        $req = Request::create('/admin/purchases', 'POST', [
            'supplier_id' => '',
            'category' => Purchase::CATEGORY_OPS,
            'purchase_date' => now()->format('Y-m-d'),
            'status' => 'received',
            'items' => [
                [
                    'inventory_id' => $opsItem->id,
                    'quantity' => 10,
                    'price' => 100000,
                    'unit_price' => 10000,
                    'is_total_price' => 1,
                ],
            ],
        ]);

        $res = app(PurchaseController::class)->store($req);
        $this->assertEquals(302, $res->getStatusCode());
        $this->assertNull(session('error'));

        $purchase = Purchase::latest('id')->first();
        $this->assertNull($purchase->supplier_id);
        $this->assertEquals(Purchase::CATEGORY_OPS, $purchase->category);
        $this->assertEquals(15, $opsItem->fresh()->stock);

        // Purchase for Ops must default to a storage warehouse (Gudang) and record warehouse stock there
        $defaultStorage = Inventory::resolveDefaultWarehouse($hotel->id, Inventory::TYPE_OPS);
        $this->assertNotNull($defaultStorage);
        $this->assertEquals('storage', $defaultStorage->type);
        $this->assertEquals($defaultStorage->id, $purchase->warehouse_id);
        $this->assertEquals(
            15,
            InventoryWarehouseStock::where('inventory_id', $opsItem->id)
                ->where('warehouse_id', $defaultStorage->id)
                ->value('stock')
        );

        $mutation = InventoryMutation::where('inventory_id', $opsItem->id)->latest('id')->first();
        $this->assertEquals('in', $mutation->type);
        $this->assertEquals(10, $mutation->quantity);
        $this->assertEquals(5, $mutation->stock_before);
        $this->assertEquals(15, $mutation->stock_after);
        $this->assertEquals($txBefore, Transaction::withoutGlobalScopes()->count());
    }

    public function test_barang_ops_decrement_requires_reason_and_logs_piket_mutation(): void
    {
        [$hotel] = $this->authSetup();

        $opsItem = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'SABUN OPS TEST ' . uniqid(),
            'item_type' => Inventory::TYPE_OPS,
            'category' => 'supply',
            'stock' => 25,
            'min_stock' => 5,
            'unit' => 'pcs',
            'purchase_price' => 5000,
            'price_per_unit' => 0,
            'is_active' => true,
        ]);

        $controller = app(OpsInventoryController::class);

        // Missing reason on Barang Ops decrement must fail validation
        try {
            $controller->mutate(Request::create('/admin/ops/inventory/' . $opsItem->id . '/mutate', 'POST', [
                'type' => 'out',
                'quantity' => 10,
                'reason' => '',
            ]), $opsItem);
            $this->fail('Expected ValidationException when reason is empty for Barang Ops decrement.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        // Decrement 10 with reason "buat piket" succeeds
        $res = $controller->mutate(Request::create('/admin/ops/inventory/' . $opsItem->id . '/mutate', 'POST', [
            'type' => 'out',
            'quantity' => 10,
            'reason' => 'buat piket',
        ]), $opsItem);
        $this->assertEquals(302, $res->getStatusCode());
        $this->assertEquals(15, $opsItem->fresh()->stock);

        $mut = InventoryMutation::where('inventory_id', $opsItem->id)->latest('id')->first();
        $this->assertEquals('out', $mut->type);
        $this->assertEquals(10, $mut->quantity);
        $this->assertEquals(25, $mut->stock_before);
        $this->assertEquals(15, $mut->stock_after);
        $this->assertEquals('buat piket', $mut->notes);
    }

    public function test_cleaning_warehouse_allows_addition_and_optional_reason_decrement(): void
    {
        [$hotel] = $this->authSetup();

        $cleanItem = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'PEL LANTAI TEST ' . uniqid(),
            'item_type' => Inventory::TYPE_OPS_GUDANG,
            'category' => 'supply',
            'stock' => 4,
            'min_stock' => 1,
            'unit' => 'pcs',
            'purchase_price' => 35000,
            'price_per_unit' => 0,
            'is_active' => true,
        ]);

        $controller = app(OpsInventoryController::class);
        $txBefore = Transaction::withoutGlobalScopes()->count();

        // Addition (+6)
        $controller->mutate(Request::create('/admin/ops/inventory/' . $cleanItem->id . '/mutate', 'POST', [
            'type' => 'in',
            'quantity' => 6,
            'reason' => '',
        ]), $cleanItem);
        $this->assertEquals(10, $cleanItem->fresh()->stock);

        // Decrement (-3) with empty/optional reason succeeds
        $controller->mutate(Request::create('/admin/ops/inventory/' . $cleanItem->id . '/mutate', 'POST', [
            'type' => 'out',
            'quantity' => 3,
            'reason' => '',
        ]), $cleanItem);
        $this->assertEquals(7, $cleanItem->fresh()->stock);
        $this->assertEquals($txBefore, Transaction::withoutGlobalScopes()->count());
    }

    public function test_non_admin_cannot_add_edit_or_increment_ops_items_but_can_decrement(): void
    {
        $hotel = Hotel::firstOrFail();
        setPermissionsTeamId($hotel->id);
        $nonAdmin = User::whereDoesntHave('roles', fn ($q) => $q->whereIn('name', ['Admin', 'Super Admin']))->first();
        if (!$nonAdmin) {
            $this->markTestSkipped('No non-admin user found.');
        }

        $nonAdmin->givePermissionTo('ops.cleaning-warehouse');
        $this->actingAs($nonAdmin);
        session(['active_hotel_id' => $hotel->id]);

        $cleanItem = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'SAPU NONADMIN TEST ' . uniqid(),
            'item_type' => Inventory::TYPE_OPS_GUDANG,
            'category' => 'supply',
            'stock' => 10,
            'min_stock' => 1,
            'unit' => 'pcs',
            'purchase_price' => 5000,
            'price_per_unit' => 0,
            'is_active' => true,
        ]);

        $controller = app(OpsInventoryController::class);

        // Cannot add new item (403)
        try {
            $controller->storeCleaning(Request::create('/admin/ops/cleaning-warehouse', 'POST', ['name' => 'X']));
            $this->fail('Expected 403 for non-admin storeCleaning');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertEquals(403, $e->getStatusCode());
        }

        // Cannot edit item (403)
        try {
            $controller->update(Request::create('/admin/ops/inventory/' . $cleanItem->id, 'PUT', ['name' => 'Y']), $cleanItem);
            $this->fail('Expected 403 for non-admin update');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertEquals(403, $e->getStatusCode());
        }

        // Cannot increment stock (403)
        try {
            $controller->mutate(Request::create('/admin/ops/inventory/' . $cleanItem->id . '/mutate', 'POST', [
                'type' => 'in',
                'quantity' => 2,
            ]), $cleanItem);
            $this->fail('Expected 403 for non-admin stock addition');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertEquals(403, $e->getStatusCode());
        }

        // CAN decrement stock
        $res = $controller->mutate(Request::create('/admin/ops/inventory/' . $cleanItem->id . '/mutate', 'POST', [
            'type' => 'out',
            'quantity' => 2,
            'reason' => '',
        ]), $cleanItem);
        $this->assertEquals(302, $res->getStatusCode());
        $this->assertEquals(8, $cleanItem->fresh()->stock);
    }

    public function test_ops_legacy_stock_reconciles_to_default_gudang_and_supports_mutation_and_transfer(): void
    {
        [$hotel] = $this->authSetup();

        $defaultStorage = Inventory::resolveDefaultWarehouse($hotel->id, Inventory::TYPE_OPS);
        $this->assertNotNull($defaultStorage);
        $this->assertEquals('storage', $defaultStorage->type);

        $secondGudang = Warehouse::withoutGlobalScopes()->create([
            'hotel_id' => $hotel->id,
            'name' => 'GUDANG CADANGAN OPS TEST',
            'type' => 'storage',
            'is_active' => true,
        ]);

        $etalase = Warehouse::where('hotel_id', $hotel->id)->where('type', 'display')->first()
            ?? Warehouse::withoutGlobalScopes()->create([
                'hotel_id' => $hotel->id,
                'name' => 'ETALASE TEST',
                'type' => 'display',
                'is_active' => true,
            ]);

        // Reproduce legacy state: stock=23 from Ops PO, stale ETALASE=0 row
        $opsItem = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'AIR MINERAL AMENITIES TEST ' . uniqid(),
            'item_type' => Inventory::TYPE_OPS,
            'category' => 'supply',
            'stock' => 23,
            'min_stock' => 5,
            'unit' => 'pcs',
            'purchase_price' => 0,
            'price_per_unit' => 0,
            'is_active' => true,
        ]);
        InventoryWarehouseStock::create([
            'inventory_id' => $opsItem->id,
            'warehouse_id' => $etalase->id,
            'stock' => 0,
        ]);

        // Syncing reconciles 23 pcs into default storage Gudang and removes stale ETALASE: 0
        $opsItem->syncOpsWarehouseStock();
        $this->assertEquals(
            23,
            InventoryWarehouseStock::where('inventory_id', $opsItem->id)
                ->where('warehouse_id', $defaultStorage->id)
                ->value('stock')
        );
        $this->assertFalse(
            InventoryWarehouseStock::where('inventory_id', $opsItem->id)
                ->where('warehouse_id', $etalase->id)
                ->exists()
        );

        // Add stock directly into second Gudang via InventoryController::mutation()
        $invController = app(InventoryController::class);
        $inRes = $invController->mutation(Request::create('/admin/inventory/' . $opsItem->id . '/mutation', 'POST', [
            'type' => 'in',
            'warehouse_id' => $secondGudang->id,
            'quantity' => 7,
            'notes' => 'Tambah ke gudang cadangan',
        ]), $opsItem);
        $this->assertEquals(302, $inRes->getStatusCode());
        $this->assertEquals(30, $opsItem->fresh()->stock);
        $this->assertEquals(
            7,
            InventoryWarehouseStock::where('inventory_id', $opsItem->id)
                ->where('warehouse_id', $secondGudang->id)
                ->value('stock')
        );

        // Transfer 10 pcs from default Gudang to second Gudang via InventoryController::mutation()
        $transferRes = $invController->mutation(Request::create('/admin/inventory/' . $opsItem->id . '/mutation', 'POST', [
            'type' => 'transfer',
            'from_warehouse_id' => $defaultStorage->id,
            'to_warehouse_id' => $secondGudang->id,
            'quantity' => 10,
            'notes' => 'Pindah ke gudang cadangan',
        ]), $opsItem->fresh());
        $this->assertEquals(302, $transferRes->getStatusCode());
        $this->assertEquals(30, $opsItem->fresh()->stock);
        $this->assertEquals(
            13,
            InventoryWarehouseStock::where('inventory_id', $opsItem->id)
                ->where('warehouse_id', $defaultStorage->id)
                ->value('stock')
        );
        $this->assertEquals(
            17,
            InventoryWarehouseStock::where('inventory_id', $opsItem->id)
                ->where('warehouse_id', $secondGudang->id)
                ->value('stock')
        );

        // Transfer 5 pcs back via WarehouseTransferController (Mutasi Lintas Gudang)
        $wtRes = app(WarehouseTransferController::class)->store(Request::create('/admin/warehouse-transfers', 'POST', [
            'from_warehouse_id' => $secondGudang->id,
            'to_warehouse_id' => $defaultStorage->id,
            'notes' => 'Kembalikan ke gudang utama',
            'items' => [
                ['inventory_id' => $opsItem->id, 'quantity' => 5],
            ],
        ]));
        $this->assertEquals(302, $wtRes->getStatusCode());
        $this->assertNull(session('error'));
        $this->assertEquals(
            18,
            InventoryWarehouseStock::where('inventory_id', $opsItem->id)
                ->where('warehouse_id', $defaultStorage->id)
                ->value('stock')
        );
        $this->assertEquals(
            12,
            InventoryWarehouseStock::where('inventory_id', $opsItem->id)
                ->where('warehouse_id', $secondGudang->id)
                ->value('stock')
        );
    }

    public function test_sync_warehouse_stock_command_reconciles_unallocated_ops_and_po(): void
    {
        [$hotel, $user] = $this->authSetup();

        $defaultStorage = Inventory::resolveDefaultWarehouse($hotel->id, Inventory::TYPE_OPS);
        $this->assertNotNull($defaultStorage);

        $etalase = Warehouse::where('hotel_id', $hotel->id)->where('type', 'display')->first()
            ?? Warehouse::withoutGlobalScopes()->create([
                'hotel_id' => $hotel->id,
                'name' => 'ETALASE CMD TEST',
                'type' => 'display',
                'is_active' => true,
            ]);

        $opsItem = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'CMD AIR MINERAL TEST ' . uniqid(),
            'item_type' => Inventory::TYPE_OPS,
            'category' => 'supply',
            'stock' => 23,
            'min_stock' => 5,
            'unit' => 'pcs',
            'purchase_price' => 0,
            'price_per_unit' => 0,
            'is_active' => true,
        ]);
        InventoryWarehouseStock::create([
            'inventory_id' => $opsItem->id,
            'warehouse_id' => $etalase->id,
            'stock' => 0,
        ]);

        $po = Purchase::create([
            'hotel_id' => $hotel->id,
            'supplier_id' => null,
            'category' => Purchase::CATEGORY_OPS,
            'user_id' => $user->id,
            'purchase_date' => now()->format('Y-m-d'),
            'status' => 'received',
            'warehouse_id' => null,
            'total_amount' => 0,
            'purchase_number' => 'PO-CMD-' . uniqid(),
        ]);
        \App\Models\PurchaseItem::create([
            'purchase_id' => $po->id,
            'inventory_id' => $opsItem->id,
            'quantity' => 23,
            'price' => 0,
            'subtotal' => 0,
        ]);

        // Dry run must not mutate DB
        $this->artisan('inventory:sync-warehouse-stock', [
            '--inventory' => $opsItem->id,
            '--dry-run' => true,
        ])->assertExitCode(0);

        $this->assertNull($po->fresh()->warehouse_id);
        $this->assertNull(
            InventoryWarehouseStock::where('inventory_id', $opsItem->id)
                ->where('warehouse_id', $defaultStorage->id)
                ->first()
        );

        // Actual run reconciles PO warehouse_id, adds 23 to default Gudang, removes ETALASE: 0
        $this->artisan('inventory:sync-warehouse-stock', [
            '--inventory' => $opsItem->id,
        ])->assertExitCode(0);

        $this->assertEquals($defaultStorage->id, $po->fresh()->warehouse_id);
        $this->assertEquals(
            23,
            InventoryWarehouseStock::where('inventory_id', $opsItem->id)
                ->where('warehouse_id', $defaultStorage->id)
                ->value('stock')
        );
        $this->assertFalse(
            InventoryWarehouseStock::where('inventory_id', $opsItem->id)
                ->where('warehouse_id', $etalase->id)
                ->exists()
        );
    }
}
