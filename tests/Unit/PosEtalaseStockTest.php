<?php

namespace Tests\Unit;

use App\Http\Controllers\PosController;
use App\Models\BankAccount;
use App\Models\Hotel;
use App\Models\Inventory;
use App\Models\InventoryWarehouseStock;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PosService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosEtalaseStockTest extends TestCase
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
        $user = User::firstOrFail();
        $this->actingAs($user);
        session(['active_hotel_id' => $hotel->id]);

        $etalase = Warehouse::withoutGlobalScopes()
            ->where('hotel_id', $hotel->id)
            ->where('type', 'display')
            ->where('is_active', true)
            ->orderBy('id')
            ->first()
            ?? Warehouse::withoutGlobalScopes()->create([
                'hotel_id' => $hotel->id,
                'name' => 'TEST ETALASE',
                'type' => 'display',
                'is_active' => true,
            ]);

        $gudang = Warehouse::withoutGlobalScopes()
            ->where('hotel_id', $hotel->id)
            ->where('type', 'storage')
            ->where('is_active', true)
            ->orderBy('id')
            ->first()
            ?? Warehouse::withoutGlobalScopes()->create([
                'hotel_id' => $hotel->id,
                'name' => 'TEST GUDANG',
                'type' => 'storage',
                'is_active' => true,
            ]);

        return [$hotel, $etalase, $gudang];
    }

    public function test_gudang_only_items_are_excluded_from_pos_etalase_and_cannot_be_sold(): void
    {
        [$hotel, $etalase, $gudang] = $this->authSetup();

        $gudangOnlyItem = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'GUDANG ONLY COFFEE ' . uniqid(),
            'item_type' => Inventory::TYPE_PRODUK,
            'category' => 'beverage',
            'stock' => 50,
            'min_stock' => 5,
            'unit' => 'pcs',
            'purchase_price' => 3000,
            'price_per_unit' => 7000,
            'is_active' => true,
        ]);
        InventoryWarehouseStock::create([
            'inventory_id' => $gudangOnlyItem->id,
            'warehouse_id' => $gudang->id,
            'stock' => 50,
        ]);

        $etalaseItem = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'ETALASE SNACK ' . uniqid(),
            'item_type' => Inventory::TYPE_PRODUK,
            'category' => 'food',
            'stock' => 19,
            'min_stock' => 2,
            'unit' => 'pcs',
            'purchase_price' => 4000,
            'price_per_unit' => 8000,
            'is_active' => true,
        ]);
        InventoryWarehouseStock::create([
            'inventory_id' => $etalaseItem->id,
            'warehouse_id' => $etalase->id,
            'stock' => 4,
        ]);
        InventoryWarehouseStock::create([
            'inventory_id' => $etalaseItem->id,
            'warehouse_id' => $gudang->id,
            'stock' => 15,
        ]);

        // PosController::create must show only etalaseItem, NOT gudangOnlyItem
        $view = app(PosController::class)->create(Request::create('/admin/pos/create', 'GET'));
        $listedIds = $view->getData()['inventoryItems']->pluck('id')->all();

        $this->assertContains($etalaseItem->id, $listedIds);
        $this->assertNotContains($gudangOnlyItem->id, $listedIds);
        $this->assertEquals(0, $gudangOnlyItem->etalaseStock());
        $this->assertEquals(4, $etalaseItem->etalaseStock());

        // Attempting to sell gudangOnlyItem must fail and leave Gudang stock untouched
        $posService = app(PosService::class);
        $account = BankAccount::where('hotel_id', $hotel->id)->first();
        try {
            $posService->createOrder([
                'bank_account_id' => $account?->id,
                'payment_method' => 'cash',
                'order_type' => 'pos',
            ], [
                ['inventory_id' => $gudangOnlyItem->id, 'item_name' => $gudangOnlyItem->name, 'quantity' => 1, 'price_per_unit' => 7000],
            ]);
            $this->fail('Expected exception when selling item that only has stock in Gudang.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Etalase', $e->getMessage());
        }

        $this->assertEquals(50, $gudangOnlyItem->fresh()->stock);
        $this->assertEquals(
            50,
            InventoryWarehouseStock::where('inventory_id', $gudangOnlyItem->id)
                ->where('warehouse_id', $gudang->id)
                ->value('stock')
        );
    }

    public function test_pos_sale_and_add_item_deduct_only_etalase_and_delete_restores_etalase(): void
    {
        [$hotel, $etalase, $gudang] = $this->authSetup();
        $account = BankAccount::where('hotel_id', $hotel->id)->first();

        $item = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'MIXED STOCK DRINK ' . uniqid(),
            'item_type' => Inventory::TYPE_PRODUK,
            'category' => 'beverage',
            'stock' => 19,
            'min_stock' => 2,
            'unit' => 'pcs',
            'purchase_price' => 3000,
            'price_per_unit' => 6000,
            'is_active' => true,
        ]);
        InventoryWarehouseStock::create([
            'inventory_id' => $item->id,
            'warehouse_id' => $etalase->id,
            'stock' => 4,
        ]);
        InventoryWarehouseStock::create([
            'inventory_id' => $item->id,
            'warehouse_id' => $gudang->id,
            'stock' => 15,
        ]);

        $posService = app(PosService::class);

        // Selling 5 (> 4 in Etalase, even though total stock is 19) must fail
        try {
            $posService->createOrder([
                'bank_account_id' => $account?->id,
                'payment_method' => 'cash',
                'order_type' => 'pos',
            ], [
                ['inventory_id' => $item->id, 'item_name' => $item->name, 'quantity' => 5, 'price_per_unit' => 6000],
            ]);
            $this->fail('Expected exception when requested qty exceeds Etalase stock.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Etalase', $e->getMessage());
        }

        // Selling 2 via createOrder deducts Etalase (4 -> 2), total stock (19 -> 17), Gudang stays 15
        $order = $posService->createOrder([
            'bank_account_id' => $account?->id,
            'payment_method' => 'cash',
            'order_type' => 'pos',
        ], [
            ['inventory_id' => $item->id, 'item_name' => $item->name, 'quantity' => 2, 'price_per_unit' => 6000],
        ]);

        $this->assertEquals(2, InventoryWarehouseStock::where('inventory_id', $item->id)->where('warehouse_id', $etalase->id)->value('stock'));
        $this->assertEquals(15, InventoryWarehouseStock::where('inventory_id', $item->id)->where('warehouse_id', $gudang->id)->value('stock'));
        $this->assertEquals(17, $item->fresh()->stock);

        // Adding 1 more via addItemToOrder deducts Etalase (2 -> 1), Gudang stays 15
        $posService->addItemToOrder($order, [
            'inventory_id' => $item->id,
            'item_name' => $item->name,
            'quantity' => 1,
            'price_per_unit' => 6000,
        ]);

        $this->assertEquals(1, InventoryWarehouseStock::where('inventory_id', $item->id)->where('warehouse_id', $etalase->id)->value('stock'));
        $this->assertEquals(15, InventoryWarehouseStock::where('inventory_id', $item->id)->where('warehouse_id', $gudang->id)->value('stock'));
        $this->assertEquals(16, $item->fresh()->stock);

        // Deleting order restores Etalase (1 -> 4), total stock (16 -> 19), Gudang stays 15
        $posService->deleteOrder($order->fresh());

        $this->assertEquals(4, InventoryWarehouseStock::where('inventory_id', $item->id)->where('warehouse_id', $etalase->id)->value('stock'));
        $this->assertEquals(15, InventoryWarehouseStock::where('inventory_id', $item->id)->where('warehouse_id', $gudang->id)->value('stock'));
        $this->assertEquals(19, $item->fresh()->stock);
    }
}
