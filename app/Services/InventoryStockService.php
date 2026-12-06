<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\InventoryWarehouseStock;
use App\Models\Warehouse;

class InventoryStockService
{
    /**
     * Find the display (Etalase) warehouse for a hotel, falling back to the first warehouse.
     */
    public function getDisplayWarehouse(int $hotelId): ?Warehouse
    {
        return Warehouse::where('hotel_id', $hotelId)
            ->where('type', 'display')
            ->first()
            ?? Warehouse::where('hotel_id', $hotelId)->orderBy('id')->first();
    }

    /**
     * Find the primary storage (first created) warehouse for a hotel.
     */
    public function getPrimaryWarehouse(int $hotelId): ?Warehouse
    {
        return Warehouse::where('hotel_id', $hotelId)->orderBy('id')->first();
    }

    /**
     * Get the sellable stock (Etalase / display warehouse) for an inventory item.
     * Falls back to inventories.stock only if no warehouse stocks exist for the item.
     */
    public function getSellableStock(Inventory $inventory): int
    {
        $stocks = $inventory->relationLoaded('warehouseStocks')
            ? $inventory->warehouseStocks
            : $inventory->warehouseStocks()->with('warehouse')->get();

        if ($stocks->isEmpty()) {
            return max(0, (int) $inventory->stock);
        }

        $displayStocks = $stocks->filter(fn ($ws) => ($ws->warehouse?->type ?? '') === 'display');
        if ($displayStocks->isNotEmpty()) {
            return max(0, (int) $displayStocks->sum('stock'));
        }

        // If the hotel has a display warehouse configured but this item only has stock in storage warehouses,
        // sellable stock at Etalase is 0 until transferred. Otherwise sum the fallback warehouse.
        $hasDisplayWarehouse = Warehouse::where('hotel_id', $inventory->hotel_id)
            ->where('type', 'display')
            ->exists();

        if ($hasDisplayWarehouse) {
            return 0;
        }

        return max(0, (int) $stocks->sum('stock'));
    }

    /**
     * Get breakdown of Etalase, Gudang, and total stock for UI display.
     */
    public function getStockBreakdown(Inventory $inventory): array
    {
        $stocks = $inventory->relationLoaded('warehouseStocks')
            ? $inventory->warehouseStocks
            : $inventory->warehouseStocks()->with('warehouse')->get();

        if ($stocks->isEmpty()) {
            $fallback = max(0, (int) $inventory->stock);
            return [
                'sellable' => $fallback,
                'etalase' => $fallback,
                'gudang' => 0,
                'total' => $fallback,
                'has_warehouses' => false,
            ];
        }

        $etalase = (int) $stocks->filter(fn ($ws) => ($ws->warehouse?->type ?? '') === 'display')->sum('stock');
        $gudang = (int) $stocks->filter(fn ($ws) => ($ws->warehouse?->type ?? '') !== 'display')->sum('stock');
        $total = $etalase + $gudang;

        return [
            'sellable' => $this->getSellableStock($inventory),
            'etalase' => max(0, $etalase),
            'gudang' => max(0, $gudang),
            'total' => max(0, $total),
            'has_warehouses' => true,
        ];
    }

    /**
     * Synchronize inventories.stock to always equal the sum of all warehouse stocks
     * (Etalase + Gudang) when warehouse stock tracking exists for this item.
     */
    public function syncInventoryTotalStock(Inventory $inventory): int
    {
        $hasWarehouseStocks = InventoryWarehouseStock::where('inventory_id', $inventory->id)->exists();
        if (!$hasWarehouseStocks) {
            return max(0, (int) $inventory->stock);
        }

        $total = max(0, (int) InventoryWarehouseStock::where('inventory_id', $inventory->id)->sum('stock'));
        if ((int) $inventory->stock !== $total) {
            $inventory->stock = $total;
            $inventory->save();
        }

        return $total;
    }

    /**
     * Safely auto-sync an inventory item's stock column on display (index/show)
     * using eager-loaded warehouseStocks, excluding rental items and zero-wipeout cases.
     */
    public function syncIfSafeForDisplay(Inventory $inventory): int
    {
        if (!$inventory->relationLoaded('warehouseStocks') || $inventory->warehouseStocks->isEmpty()) {
            return max(0, (int) $inventory->stock);
        }

        $catName = strtoupper((string) ($inventory->inventoryCategory?->name ?? ''));
        if (str_contains($catName, 'SEWA') || str_contains($catName, 'RENTAL')) {
            return max(0, (int) $inventory->stock);
        }

        $warehouseSum = max(0, (int) $inventory->warehouseStocks->sum('stock'));
        $currentStock = (int) $inventory->stock;

        if ($warehouseSum === 0 && $currentStock > 0) {
            return $currentStock;
        }

        if ($currentStock !== $warehouseSum) {
            $inventory->stock = $warehouseSum;
            $inventory->save();
        }

        return $warehouseSum;
    }

    /**
     * Deduct stock for a POS or Booking Extra Charge sale.
     * Regular POS sales strictly validate and deduct from the Etalase (display) warehouse.
     *
     * @throws \Exception
     */
    public function deductForSale(Inventory $inventory, int $quantity, bool $isRental = false): Inventory
    {
        $lockedInventory = Inventory::withoutGlobalScopes()->where('id', $inventory->id)->lockForUpdate()->firstOrFail();
        $hasWarehouseStocks = InventoryWarehouseStock::where('inventory_id', $lockedInventory->id)->exists();

        if ($isRental) {
            if ($lockedInventory->stock < $quantity) {
                throw new \Exception("Stok sewa {$lockedInventory->name} tidak mencukupi. Tersedia: {$lockedInventory->stock}, Diminta: {$quantity}");
            }

            if ($hasWarehouseStocks) {
                $targetWh = $this->getDisplayWarehouse((int) $lockedInventory->hotel_id);
                $whStock = $targetWh
                    ? InventoryWarehouseStock::where('inventory_id', $lockedInventory->id)
                        ->where('warehouse_id', $targetWh->id)
                        ->lockForUpdate()
                        ->first()
                    : null;

                if (!$whStock || $whStock->stock < $quantity) {
                    $whStock = InventoryWarehouseStock::where('inventory_id', $lockedInventory->id)
                        ->where('stock', '>=', $quantity)
                        ->lockForUpdate()
                        ->first();
                }

                if ($whStock) {
                    $whStock->decrement('stock', $quantity);
                }

                $this->syncInventoryTotalStock($lockedInventory);
            } else {
                $lockedInventory->decrement('stock', $quantity);
            }

            return $lockedInventory->refresh();
        }

        // Regular retail sale: strictly validate & deduct from Etalase (display warehouse)
        $displayWarehouse = $this->getDisplayWarehouse((int) $lockedInventory->hotel_id);

        if ($displayWarehouse && $hasWarehouseStocks) {
            $whStock = InventoryWarehouseStock::where('inventory_id', $lockedInventory->id)
                ->where('warehouse_id', $displayWarehouse->id)
                ->lockForUpdate()
                ->first();

            $availableDisplay = (int) ($whStock?->stock ?? 0);

            if ($availableDisplay < $quantity) {
                $gudangStock = (int) InventoryWarehouseStock::where('inventory_id', $lockedInventory->id)
                    ->where('warehouse_id', '!=', $displayWarehouse->id)
                    ->sum('stock');

                $hint = $gudangStock > 0
                    ? " (Tersedia di Gudang: {$gudangStock} — silakan mutasi ke {$displayWarehouse->name} terlebih dahulu)"
                    : '';

                throw new \Exception(
                    "Stok {$lockedInventory->name} di {$displayWarehouse->name} tidak mencukupi. Tersedia: {$availableDisplay}, Diminta: {$quantity}{$hint}"
                );
            }

            $whStock->decrement('stock', $quantity);
            $this->syncInventoryTotalStock($lockedInventory);

            return $lockedInventory->refresh();
        }

        // Fallback for items without any warehouse stock records
        if ($lockedInventory->stock < $quantity) {
            throw new \Exception("Stok {$lockedInventory->name} tidak mencukupi. Tersedia: {$lockedInventory->stock}, Diminta: {$quantity}");
        }

        $lockedInventory->decrement('stock', $quantity);

        if ($displayWarehouse) {
            InventoryWarehouseStock::firstOrCreate(
                ['inventory_id' => $lockedInventory->id, 'warehouse_id' => $displayWarehouse->id],
                ['stock' => max(0, (int) $lockedInventory->stock)]
            );
        }

        return $lockedInventory->refresh();
    }

    /**
     * Restore stock when a POS order item is deleted or a non-cancelled order is cancelled/deleted.
     */
    public function restoreFromSale(Inventory $inventory, int $quantity, bool $isRental = false): Inventory
    {
        $lockedInventory = Inventory::withoutGlobalScopes()->where('id', $inventory->id)->lockForUpdate()->firstOrFail();
        $hasWarehouseStocks = InventoryWarehouseStock::where('inventory_id', $lockedInventory->id)->exists();

        $targetWarehouse = $isRental
            ? $this->getPrimaryWarehouse((int) $lockedInventory->hotel_id)
            : $this->getDisplayWarehouse((int) $lockedInventory->hotel_id);

        if ($targetWarehouse && $hasWarehouseStocks) {
            $whStock = InventoryWarehouseStock::firstOrCreate(
                ['inventory_id' => $lockedInventory->id, 'warehouse_id' => $targetWarehouse->id],
                ['stock' => 0]
            );
            $whStock->increment('stock', $quantity);
            $this->syncInventoryTotalStock($lockedInventory);
        } else {
            $lockedInventory->increment('stock', $quantity);
        }

        return $lockedInventory->refresh();
    }

    /**
     * Add or adjust stock in a specific warehouse and synchronize total inventory stock.
     */
    public function adjustWarehouseStock(Inventory $inventory, ?int $warehouseId, string $type, int $quantity): array
    {
        $hotelId = (int) ($inventory->hotel_id ?: active_hotel_id() ?: 1);
        $warehouse = $warehouseId
            ? Warehouse::find($warehouseId)
            : $this->getDisplayWarehouse($hotelId);

        if ($warehouse && (int) $warehouse->hotel_id !== $hotelId) {
            throw new \Exception('Gudang tidak sesuai dengan cabang hotel item ini.');
        }

        if (!$warehouse) {
            // Fallback when hotel has zero warehouses defined
            $oldStock = (int) $inventory->stock;
            if ($type === 'in') {
                $inventory->increment('stock', $quantity);
            } elseif ($type === 'out') {
                if ($oldStock < $quantity) {
                    throw new \Exception("Stok {$inventory->name} tidak mencukupi. Tersedia: {$oldStock}.");
                }
                $inventory->decrement('stock', $quantity);
            } else {
                $inventory->update(['stock' => $quantity]);
            }

            return [
                'warehouse_name' => '',
                'changed_qty' => $type === 'adjustment' ? $quantity : $quantity,
            ];
        }

        $whStock = InventoryWarehouseStock::where('inventory_id', $inventory->id)
            ->where('warehouse_id', $warehouse->id)
            ->lockForUpdate()
            ->first();

        if (!$whStock) {
            $hasAnyStocks = InventoryWarehouseStock::where('inventory_id', $inventory->id)->exists();
            $initial = (!$hasAnyStocks && $warehouse->type === 'display') ? max(0, (int) $inventory->stock) : 0;
            $whStock = InventoryWarehouseStock::create([
                'inventory_id' => $inventory->id,
                'warehouse_id' => $warehouse->id,
                'stock' => $initial,
            ]);
        }

        $oldWhStock = (int) $whStock->stock;

        if ($type === 'in') {
            $whStock->increment('stock', $quantity);
        } elseif ($type === 'out') {
            if ($oldWhStock < $quantity) {
                throw new \Exception("Stok {$inventory->name} di {$warehouse->name} tidak mencukupi. Tersedia: {$oldWhStock}.");
            }
            $whStock->decrement('stock', $quantity);
        } else {
            // Adjustment (Set exact quantity for this warehouse)
            $whStock->update(['stock' => max(0, $quantity)]);
        }

        $this->syncInventoryTotalStock($inventory);

        return [
            'warehouse_name' => " ({$warehouse->name})",
            'changed_qty' => $type === 'adjustment' ? $quantity : abs($quantity),
        ];
    }
}
