<?php

namespace Tests\Unit;

use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OpsInventoryController;
use App\Http\Controllers\PurchaseController;
use App\Models\Hotel;
use App\Models\Inventory;
use App\Models\InventoryMutation;
use App\Models\Purchase;
use App\Models\Transaction;
use App\Models\User;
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
}
