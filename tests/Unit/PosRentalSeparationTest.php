<?php

namespace Tests\Unit;

use App\Models\Inventory;
use App\Models\InventoryCategory;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use Tests\TestCase;

class PosRentalSeparationTest extends TestCase
{
    public function test_inventory_is_rental_item_detects_rental_names_and_categories(): void
    {
        $sewaHanduk = new Inventory(['name' => 'SEWA HANDUK']);
        $extrabed = new Inventory(['name' => 'EXTRABED HS 1']);
        $regularHanduk = new Inventory(['name' => 'HANDUK']);
        $snack = new Inventory(['name' => 'MIE AYAM BAWANG']);

        $catSewa = new InventoryCategory(['name' => 'SEWA']);
        $categorizedRental = new Inventory(['name' => 'KURSI TAMBAHAN']);
        $categorizedRental->setRelation('inventoryCategory', $catSewa);

        $this->assertTrue($sewaHanduk->isRentalItem());
        $this->assertTrue($extrabed->isRentalItem());
        $this->assertTrue($categorizedRental->isRentalItem());
        $this->assertFalse($regularHanduk->isRentalItem());
        $this->assertFalse($snack->isRentalItem());
    }

    public function test_pos_order_is_rental_order_detects_order_type_and_rental_items(): void
    {
        $explicitRental = new PosOrder(['order_type' => 'rental']);
        $explicitRental->setRelation('items', collect());

        $legacyRental = new PosOrder(['order_type' => 'pos']);
        $legacyRental->setRelation('items', collect([
            new PosOrderItem(['item_name' => 'EXTRABED HS 1']),
        ]));

        $regularPos = new PosOrder(['order_type' => 'pos']);
        $regularPos->setRelation('items', collect([
            new PosOrderItem(['item_name' => 'AQUA BESAR']),
        ]));

        $this->assertTrue($explicitRental->isRentalOrder());
        $this->assertTrue($legacyRental->isRentalOrder());
        $this->assertFalse($regularPos->isRentalOrder());
    }

    public function test_pos_only_and_rental_only_scopes_build_expected_sql(): void
    {
        $posSql = PosOrder::withoutGlobalScopes()->posOnly()->toSql();
        $rentalSql = PosOrder::withoutGlobalScopes()->rentalOnly()->toSql();
        $invRentalSql = Inventory::withoutGlobalScopes()->rentalOnly()->toSql();
        $invExcludeSql = Inventory::withoutGlobalScopes()->excludeRental()->toSql();

        $this->assertStringContainsString('pos_orders`.`order_type` != ?', $posSql);
        $this->assertStringContainsString('pos_orders`.`order_type` = ?', $rentalSql);
        $this->assertStringContainsString('UPPER(inventories.name) LIKE ?', $invRentalSql);
        $this->assertStringContainsString('not (', strtolower($invExcludeSql));
    }
}
