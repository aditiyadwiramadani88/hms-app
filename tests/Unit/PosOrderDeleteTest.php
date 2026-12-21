<?php

namespace Tests\Unit;

use App\Models\BankAccount;
use App\Models\Hotel;
use App\Models\Inventory;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PosService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosOrderDeleteTest extends TestCase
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

    private function authSetup(): Hotel
    {
        $hotel = Hotel::firstOrFail();
        $user = User::firstOrFail();
        $this->actingAs($user);
        session(['active_hotel_id' => $hotel->id]);

        return $hotel;
    }

    public function test_delete_item_from_paid_order_restores_stock_and_reverses_payment(): void
    {
        $hotel = $this->authSetup();
        $account = BankAccount::where('hotel_id', $hotel->id)->firstOrFail();
        $initialBalance = (float) $account->balance;

        $inv = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'TEST POS DEL ITEM ' . uniqid(),
            'item_type' => Inventory::TYPE_PRODUK,
            'category' => 'beverage',
            'stock' => 20,
            'min_stock' => 2,
            'unit' => 'pcs',
            'purchase_price' => 3000,
            'price_per_unit' => 5000,
            'is_active' => true,
        ]);

        $posService = app(PosService::class);
        $order = $posService->createOrder([
            'bank_account_id' => $account->id,
            'payment_method' => 'cash',
            'order_type' => 'pos',
        ], [
            ['inventory_id' => $inv->id, 'item_name' => $inv->name, 'quantity' => 1, 'price_per_unit' => 5000],
            ['inventory_id' => $inv->id, 'item_name' => $inv->name, 'quantity' => 2, 'price_per_unit' => 5000],
        ]);

        $this->assertEquals('paid', $order->fresh()->payment_status);
        $this->assertEquals(17, $inv->fresh()->stock);
        $this->assertEqualsWithDelta($initialBalance + 15000, (float) $account->fresh()->balance, 0.01);

        // Delete first item (Rp 5.000) from paid order -> succeeds
        $firstItem = $order->items()->orderBy('id')->first();
        $posService->deleteItemFromOrder($firstItem);

        $this->assertEquals(18, $inv->fresh()->stock);
        $this->assertEqualsWithDelta(10000, (float) $order->fresh()->total_amount, 0.01);
        $this->assertEqualsWithDelta($initialBalance + 10000, (float) $account->fresh()->balance, 0.01);

        // Delete last item (Rp 10.000) -> removes order + tx & restores all stock/balance
        $lastItem = $order->items()->first();
        $posService->deleteItemFromOrder($lastItem);

        $this->assertNull(PosOrder::find($order->id));
        $this->assertEquals(20, $inv->fresh()->stock);
        $this->assertEqualsWithDelta($initialBalance, (float) $account->fresh()->balance, 0.01);
        $this->assertFalse(Transaction::where('reference_id', $order->order_number)->exists());
    }

    public function test_delete_cancelled_order_and_item_succeeds(): void
    {
        $hotel = $this->authSetup();

        $inv = Inventory::create([
            'hotel_id' => $hotel->id,
            'name' => 'TEST CANCELLED POS ' . uniqid(),
            'item_type' => Inventory::TYPE_PRODUK,
            'category' => 'beverage',
            'stock' => 10,
            'min_stock' => 1,
            'unit' => 'pcs',
            'purchase_price' => 2000,
            'price_per_unit' => 5000,
            'is_active' => true,
        ]);

        $order = PosOrder::create([
            'hotel_id' => $hotel->id,
            'user_id' => auth()->id(),
            'subtotal' => 10000,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'total_amount' => 10000,
            'payment_method' => 'cash',
            'payment_status' => 'unpaid',
            'status' => 'cancelled',
            'order_type' => 'pos',
        ]);
        $item1 = PosOrderItem::create([
            'pos_order_id' => $order->id,
            'inventory_id' => $inv->id,
            'item_name' => $inv->name,
            'quantity' => 1,
            'price_per_unit' => 5000,
            'cost_price' => 2000,
            'subtotal' => 5000,
        ]);
        PosOrderItem::create([
            'pos_order_id' => $order->id,
            'inventory_id' => $inv->id,
            'item_name' => $inv->name,
            'quantity' => 1,
            'price_per_unit' => 5000,
            'cost_price' => 2000,
            'subtotal' => 5000,
        ]);

        $posService = app(PosService::class);
        $posService->deleteItemFromOrder($item1);
        $this->assertEquals(1, $order->items()->count());

        $posService->deleteOrder($order->fresh());
        $this->assertNull(PosOrder::find($order->id));
    }
}
