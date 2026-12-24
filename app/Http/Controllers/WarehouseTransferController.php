<?php

namespace App\Http\Controllers;

use App\Models\Warehouse;
use App\Models\WarehouseTransfer;
use App\Models\WarehouseTransferItem;
use App\Models\InventoryWarehouseStock;
use App\Models\Inventory;
use App\Models\InventoryMutation;
use App\Traits\AjaxResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class WarehouseTransferController extends Controller
{
    use AjaxResponse;

    public function index()
    {
        $hotelId = active_hotel_id();

        $transfers = WarehouseTransfer::with(['fromWarehouse.hotel', 'toWarehouse.hotel', 'items.inventory', 'creator'])
            ->where(function ($query) use ($hotelId) {
                $query->whereHas('fromWarehouse', function ($q) use ($hotelId) {
                    $q->where('hotel_id', $hotelId);
                })->orWhereHas('toWarehouse', function ($q) use ($hotelId) {
                    $q->where('hotel_id', $hotelId);
                });
            })
            ->latest()
            ->get();

        $sourceWarehouses = Warehouse::where('hotel_id', $hotelId)
            ->orderByRaw("CASE WHEN type = 'storage' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        $allWarehouses = Warehouse::with('hotel')
            ->orderByRaw('CASE WHEN hotel_id = ? THEN 0 ELSE 1 END', [$hotelId])
            ->orderByRaw("CASE WHEN type = 'display' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        $inventories = Inventory::where('hotel_id', $hotelId)
            ->where(function ($q) {
                $q->whereIn('item_type', [Inventory::TYPE_PRODUK, Inventory::TYPE_OPS, Inventory::TYPE_OPS_GUDANG])
                    ->orWhereNull('item_type');
            })
            ->excludeRental()
            ->with('warehouseStocks')
            ->orderBy('name')
            ->get();

        $anyOpsSynced = false;
        foreach ($inventories as $inv) {
            if ($inv->isOpsItem() && $inv->syncOpsWarehouseStock()) {
                $anyOpsSynced = true;
            }
        }
        if ($anyOpsSynced) {
            $inventories->load('warehouseStocks');
        }

        // Build per-warehouse available stock map so UI shows real stock in the selected source warehouse
        $warehouseStockMap = [];
        $primaryDisplayId = $sourceWarehouses->firstWhere('type', 'display')?->id;
        $primaryStorageId = Inventory::resolveDefaultWarehouse($hotelId, Inventory::TYPE_OPS)?->id;
        foreach ($sourceWarehouses as $wh) {
            $warehouseStockMap[$wh->id] = [];
            foreach ($inventories as $inv) {
                $stockRow = $inv->warehouseStocks->firstWhere('warehouse_id', $wh->id);
                $fallbackWhId = $inv->isOpsItem() ? $primaryStorageId : $primaryDisplayId;
                if ($stockRow !== null) {
                    $qty = max(0, (int) $stockRow->stock);
                } elseif ($inv->warehouseStocks->isEmpty() && $wh->id === $fallbackWhId) {
                    $qty = max(0, (int) $inv->stock);
                } else {
                    $qty = 0;
                }
                $warehouseStockMap[$wh->id][$inv->id] = $qty;
            }
        }

        $defaultStorageWarehouse = $sourceWarehouses->firstWhere('type', 'storage');
        $defaultDisplayWarehouse = $sourceWarehouses->firstWhere('type', 'display');

        $inventoryPayload = $inventories->map(function ($inv) {
            return [
                'id' => $inv->id,
                'name' => $inv->name,
                'stock' => (int) $inv->stock,
                'unit' => $inv->unit ?? 'pcs',
            ];
        })->values();

        return view('pos.warehouse.transfer.index', compact(
            'transfers',
            'sourceWarehouses',
            'allWarehouses',
            'inventories',
            'inventoryPayload',
            'warehouseStockMap',
            'defaultStorageWarehouse',
            'defaultDisplayWarehouse'
        ));
    }

    public function store(Request $request)
    {
        $request->validate([
            'from_warehouse_id' => 'required|exists:warehouses,id',
            'to_warehouse_id' => 'required|exists:warehouses,id|different:from_warehouse_id',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.inventory_id' => 'required|exists:inventories,id',
            'items.*.quantity' => 'required|integer|min:1',
        ]);

        // Aggregate duplicate inventory_id rows so stock validation & transfer items stay accurate
        $aggregatedItems = [];
        foreach ($request->items as $item) {
            $invId = (int) $item['inventory_id'];
            $aggregatedItems[$invId] = ($aggregatedItems[$invId] ?? 0) + (int) $item['quantity'];
        }

        DB::beginTransaction();
        try {
            $fromWarehouse = Warehouse::findOrFail($request->from_warehouse_id);
            $targetWarehouse = Warehouse::findOrFail($request->to_warehouse_id);
            $isCrossBranch = $targetWarehouse->hotel_id !== $fromWarehouse->hotel_id;

            $transfer = WarehouseTransfer::create([
                'from_warehouse_id' => $request->from_warehouse_id,
                'to_warehouse_id' => $request->to_warehouse_id,
                'status' => 'completed',
                'transfer_date' => now(),
                'created_by' => Auth::id() ?? auth()->id(),
                'notes' => $request->notes,
            ]);

            foreach ($aggregatedItems as $inventoryId => $quantity) {
                $inventory = Inventory::findOrFail($inventoryId);

                if ($inventory->isOpsItem()) {
                    $inventory->syncOpsWarehouseStock();
                }

                $sourceStock = InventoryWarehouseStock::where('inventory_id', $inventory->id)
                    ->where('warehouse_id', $request->from_warehouse_id)
                    ->lockForUpdate()
                    ->first();

                if (!$sourceStock) {
                    $hasAnyWarehouseStock = InventoryWarehouseStock::where('inventory_id', $inventory->id)->exists();
                    $defaultWhId = Inventory::resolveDefaultWarehouse($inventory->hotel_id, $inventory->item_type)?->id;
                    $initialStock = (!$hasAnyWarehouseStock && $fromWarehouse->id === $defaultWhId)
                        ? max(0, (int) $inventory->stock)
                        : 0;

                    $sourceStock = InventoryWarehouseStock::create([
                        'inventory_id' => $inventory->id,
                        'warehouse_id' => $request->from_warehouse_id,
                        'stock' => $initialStock,
                    ]);
                }

                if ($sourceStock->stock < $quantity) {
                    throw new \Exception("Stok {$inventory->name} tidak mencukupi di {$fromWarehouse->name}. Tersedia: {$sourceStock->stock}");
                }

                $sourceStock->decrement('stock', $quantity);
                $stockBefore = (int) $inventory->stock;

                if ($isCrossBranch) {
                    $inventory->decrement('stock', $quantity);
                }

                WarehouseTransferItem::create([
                    'warehouse_transfer_id' => $transfer->id,
                    'inventory_id' => $inventory->id,
                    'quantity' => $quantity,
                ]);

                $targetInventoryId = $inventory->id;

                if ($isCrossBranch) {
                    $targetInventory = Inventory::withoutGlobalScopes()
                        ->where('hotel_id', $targetWarehouse->hotel_id)
                        ->where('name', $inventory->name)
                        ->first();

                    if (!$targetInventory) {
                        $targetInventory = $inventory->replicate();
                        $targetInventory->hotel_id = $targetWarehouse->hotel_id;
                        $targetInventory->stock = 0;
                        $targetInventory->save();
                    }
                    $targetInventoryId = $targetInventory->id;
                }

                $targetStock = InventoryWarehouseStock::firstOrCreate(
                    [
                        'inventory_id' => $targetInventoryId,
                        'warehouse_id' => $targetWarehouse->id
                    ],
                    ['stock' => 0]
                );

                $targetStock->increment('stock', $quantity);

                if ($isCrossBranch) {
                    $targetInventory->increment('stock', $quantity);
                }

                // Log into InventoryMutation so mutation history tracks this transfer
                InventoryMutation::create([
                    'hotel_id' => active_hotel_id() ?: ($inventory->hotel_id ?? 1),
                    'inventory_id' => $inventory->id,
                    'user_id' => Auth::id() ?? auth()->id(),
                    'type' => 'transfer',
                    'quantity' => $quantity,
                    'stock_before' => $stockBefore,
                    'stock_after' => (int) $inventory->fresh()->stock,
                    'notes' => "Mutasi dari {$fromWarehouse->name} ke {$targetWarehouse->name}" . ($request->notes ? " - {$request->notes}" : ''),
                    'reference_type' => WarehouseTransfer::class,
                    'reference_id' => $transfer->id,
                ]);
            }

            DB::commit();

            return $this->ajaxOrRedirect('Mutasi stok berhasil disimpan.', redirect()->back()->getTargetUrl());

        } catch (\Exception $e) {
            DB::rollBack();
            if ($this->isAjaxRequest()) {
                return $this->ajaxError('Gagal mutasi stok: ' . $e->getMessage());
            }
            return redirect()->back()->with('error', $e->getMessage());
        }
    }
}
