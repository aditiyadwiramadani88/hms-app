<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\Inventory;
use App\Models\InventoryCategory;
use App\Models\InventoryMutation;
use App\Models\InventoryWarehouseStock;
use App\Models\Warehouse;
use App\Traits\AjaxResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurchaseController extends Controller
{
    use \App\Traits\AjaxResponse;

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $purchases = Purchase::with('supplier')
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->category))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('purchases.index', compact('purchases'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $hotelId = active_hotel_id() ?: 1;
        $suppliers = Supplier::orderBy('name')->get();
        $warehouses = Warehouse::where('hotel_id', $hotelId)
            ->where('is_active', true)
            ->orderByRaw("CASE WHEN type = 'storage' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();
        $defaultStorageWarehouseId = Inventory::resolveDefaultWarehouse($hotelId, Inventory::TYPE_OPS)?->id;
        $inventoryCategories = InventoryCategory::where('is_active', true)->orderBy('name')->get();

        return view('purchases.create', compact('suppliers', 'warehouses', 'defaultStorageWarehouseId', 'inventoryCategories'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $category = $request->input('category', Purchase::CATEGORY_PRODUK);
        $requireWarehouse = $request->input('status') === 'received' && $category === Purchase::CATEGORY_PRODUK;

        $validated = $request->validate([
            'supplier_id' => 'nullable|exists:suppliers,id',
            'category' => 'required|in:produk,ops,ops_gudang',
            'purchase_date' => 'required|date',
            'status' => 'required|in:draft,received',
            'warehouse_id' => ($requireWarehouse ? 'required' : 'nullable') . '|exists:warehouses,id',
            'items' => 'required|array|min:1',
            'items.*.inventory_id' => 'required|exists:inventories,id',
            'items.*.quantity' => 'required|numeric|min:1',
            'items.*.price' => 'required|numeric|min:0',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.is_total_price' => 'nullable',
        ]);

        try {
            DB::beginTransaction();

            $totalAmount = 0;
            foreach ($validated['items'] as $item) {
                $qty = max(0.0001, (float) $item['quantity']);
                $price = (float) $item['price'];
                $isTotalPrice = !empty($item['is_total_price']);
                $lineSubtotal = $isTotalPrice ? $price : ($qty * $price);
                $totalAmount += $lineSubtotal;
            }

            $hotelId = active_hotel_id() ?: 1;
            $isOpsCategory = in_array($validated['category'], [Purchase::CATEGORY_OPS, Purchase::CATEGORY_OPS_GUDANG], true);
            $resolvedWarehouseId = !empty($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null;
            if (!$resolvedWarehouseId && $isOpsCategory) {
                $resolvedWarehouseId = Inventory::resolveDefaultWarehouse($hotelId, $validated['category'])?->id;
            }

            $purchase = Purchase::create([
                'hotel_id' => $hotelId,
                'supplier_id' => !empty($validated['supplier_id']) ? $validated['supplier_id'] : null,
                'category' => $validated['category'],
                'user_id' => Auth::id(),
                'purchase_date' => $validated['purchase_date'],
                'status' => $validated['status'],
                'warehouse_id' => $resolvedWarehouseId,
                'total_amount' => $totalAmount,
                'purchase_number' => 'PO-' . date('Ymd') . '-' . Str::upper(Str::random(4)),
            ]);
            $purchase->load('warehouse');

            foreach ($validated['items'] as $itemData) {
                $qty = max(0.0001, (float) $itemData['quantity']);
                $price = (float) $itemData['price'];
                $isTotalPrice = !empty($itemData['is_total_price']);

                if ($isTotalPrice) {
                    $lineSubtotal = $price;
                    $unitPrice = isset($itemData['unit_price']) && is_numeric($itemData['unit_price']) && (float) $itemData['unit_price'] > 0
                        ? (float) $itemData['unit_price']
                        : ($lineSubtotal / $qty);
                } else {
                    $unitPrice = $price;
                    $lineSubtotal = $qty * $unitPrice;
                }

                PurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'inventory_id' => $itemData['inventory_id'],
                    'quantity' => $qty,
                    'price' => $unitPrice,
                    'subtotal' => $lineSubtotal,
                ]);

                if ($purchase->status == 'received') {
                    $inventory = Inventory::find($itemData['inventory_id']);
                    if ($inventory) {
                        if ($inventory->isOpsItem()) {
                            $inventory->syncOpsWarehouseStock();
                        }

                        $stockBefore = (int) $inventory->stock;
                        $addedQty = (int) round($qty);
                        $inventory->stock = $stockBefore + $addedQty;
                        $inventory->purchase_price = $unitPrice;
                        $inventory->save();

                        if ($purchase->warehouse_id) {
                            $warehouseStock = InventoryWarehouseStock::firstOrCreate(
                                ['inventory_id' => $inventory->id, 'warehouse_id' => $purchase->warehouse_id],
                                ['stock' => 0]
                            );
                            $warehouseStock->increment('stock', $addedQty);
                        }

                        $warehouseName = $purchase->warehouse?->name;
                        $destLabel = $purchase->category === Purchase::CATEGORY_PRODUK
                            ? ($warehouseName ?? 'Gudang')
                            : ($warehouseName ? $purchase->categoryLabel() . ' (' . $warehouseName . ')' : $purchase->categoryLabel());

                        InventoryMutation::create([
                            'hotel_id' => $purchase->hotel_id,
                            'inventory_id' => $inventory->id,
                            'user_id' => Auth::id(),
                            'type' => 'in',
                            'quantity' => $addedQty,
                            'stock_before' => $stockBefore,
                            'stock_after' => (int) $inventory->stock,
                            'notes' => 'From Purchase Order #' . $purchase->purchase_number . ' -> ' . $destLabel,
                            'reference_type' => Purchase::class,
                            'reference_id' => $purchase->id,
                        ]);
                    }
                }
            }

            DB::commit();

            return $this->ajaxOrRedirect('Purchase order created successfully.', route('purchases.index'), [
                'purchase' => $purchase,
                'redirect' => route('purchases.index'),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            if ($this->isAjaxRequest()) return $this->ajaxError('Failed to create purchase order. Error: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to create purchase order. Error: ' . $e->getMessage())->withInput();
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Purchase $purchase)
    {
        $purchase->load(['items.inventory', 'supplier', 'user', 'warehouse']);
        return view('purchases.show', compact('purchase'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Purchase $purchase)
    {
        $purchase->load(['items.inventory', 'supplier', 'user', 'warehouse']);
        $warehouses = Warehouse::where('hotel_id', $purchase->hotel_id)
            ->where('is_active', true)
            ->orderByRaw("CASE WHEN type = 'storage' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();
        $defaultStorageWarehouseId = Inventory::resolveDefaultWarehouse($purchase->hotel_id, Inventory::TYPE_OPS)?->id;
        return view('purchases.edit', compact('purchase', 'warehouses', 'defaultStorageWarehouseId'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Purchase $purchase)
    {
        $isProduk = ($purchase->category ?? Purchase::CATEGORY_PRODUK) === Purchase::CATEGORY_PRODUK;
        $requireWarehouse = $isProduk && $request->input('status') === 'received';

        $request->validate([
            'status' => 'required|in:draft,received',
            'warehouse_id' => ($requireWarehouse ? 'required' : 'nullable') . '|exists:warehouses,id',
        ]);

        $oldStatus = $purchase->status;
        $newStatus = $request->status;

        try {
            DB::beginTransaction();

            $resolvedWarehouseId = $request->filled('warehouse_id')
                ? (int) $request->warehouse_id
                : $purchase->warehouse_id;

            if ($newStatus === 'received' && !$resolvedWarehouseId && !$isProduk) {
                $resolvedWarehouseId = Inventory::resolveDefaultWarehouse($purchase->hotel_id, $purchase->category)?->id;
            }

            $purchase->update([
                'status' => $newStatus,
                'warehouse_id' => $newStatus === 'received' ? $resolvedWarehouseId : $purchase->warehouse_id,
            ]);
            $purchase->load('warehouse');

            // When changing to 'received', add to inventory (+ chosen/default warehouse)
            if ($newStatus === 'received' && $oldStatus !== 'received') {
                $purchase->load('items');
                foreach ($purchase->items as $item) {
                    $inventory = Inventory::find($item->inventory_id);
                    if ($inventory) {
                        if ($inventory->isOpsItem()) {
                            $inventory->syncOpsWarehouseStock();
                        }

                        $stockBefore = (int) $inventory->stock;
                        $qty = (int) round($item->quantity);
                        $inventory->stock = $stockBefore + $qty;
                        $inventory->purchase_price = $item->price;
                        $inventory->save();

                        if ($purchase->warehouse_id) {
                            $warehouseStock = InventoryWarehouseStock::firstOrCreate(
                                ['inventory_id' => $inventory->id, 'warehouse_id' => $purchase->warehouse_id],
                                ['stock' => 0]
                            );
                            $warehouseStock->increment('stock', $qty);
                        }

                        $warehouseName = $purchase->warehouse?->name;
                        $destLabel = $isProduk
                            ? ($warehouseName ?? 'Gudang')
                            : ($warehouseName ? $purchase->categoryLabel() . ' (' . $warehouseName . ')' : $purchase->categoryLabel());

                        InventoryMutation::create([
                            'hotel_id' => $purchase->hotel_id,
                            'inventory_id' => $inventory->id,
                            'user_id' => Auth::id(),
                            'type' => 'in',
                            'quantity' => $qty,
                            'stock_before' => $stockBefore,
                            'stock_after' => (int) $inventory->stock,
                            'notes' => 'Received - PO #' . $purchase->purchase_number . ' -> ' . $destLabel,
                            'reference_type' => Purchase::class,
                            'reference_id' => $purchase->id,
                        ]);
                    }
                }
            }

            // When changing away from 'received', remove from inventory (+ warehouse if produk)
            if ($newStatus !== 'received' && $oldStatus === 'received') {
                $purchase->load('items');
                foreach ($purchase->items as $item) {
                    $inventory = Inventory::find($item->inventory_id);
                    if ($inventory) {
                        $stockBefore = (int) $inventory->stock;
                        $qty = (int) round($item->quantity);
                        $inventory->stock = max(0, $stockBefore - $qty);
                        $inventory->save();

                        if ($purchase->warehouse_id) {
                            $warehouseStock = InventoryWarehouseStock::where('inventory_id', $inventory->id)
                                ->where('warehouse_id', $purchase->warehouse_id)
                                ->first();
                            $warehouseStock?->decrement('stock', min($qty, $warehouseStock->stock));
                        }

                        InventoryMutation::create([
                            'hotel_id' => $purchase->hotel_id,
                            'inventory_id' => $inventory->id,
                            'user_id' => Auth::id(),
                            'type' => 'out',
                            'quantity' => $qty,
                            'stock_before' => $stockBefore,
                            'stock_after' => (int) $inventory->stock,
                            'notes' => 'Reverted - PO #' . $purchase->purchase_number,
                            'reference_type' => Purchase::class,
                            'reference_id' => $purchase->id,
                        ]);
                    }
                }
            }

            DB::commit();

            return $this->ajaxOrRedirect('Purchase order updated successfully.', route('purchases.index'), $purchase);
        } catch (\Exception $e) {
            DB::rollBack();
            if ($this->isAjaxRequest()) return $this->ajaxError('Failed to update purchase order. Error: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to update purchase order. Error: ' . $e->getMessage())->withInput();
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Purchase $purchase)
    {
        $this->authorize('delete transactions');

        try {
            DB::beginTransaction();

            // Revert stock if purchase was 'received'
            if ($purchase->status === 'received') {
                $purchase->load('items');
                foreach ($purchase->items as $item) {
                    $inventory = Inventory::find($item->inventory_id);
                    if ($inventory) {
                        $stockBefore = (int) $inventory->stock;
                        $qty = (int) round($item->quantity);
                        $revertQty = min($qty, $stockBefore);
                        $inventory->stock = max(0, $stockBefore - $qty);
                        $inventory->save();

                        if ($purchase->warehouse_id && $revertQty > 0) {
                            $warehouseStock = InventoryWarehouseStock::where('inventory_id', $inventory->id)
                                ->where('warehouse_id', $purchase->warehouse_id)
                                ->first();
                            $warehouseStock?->decrement('stock', min($revertQty, $warehouseStock->stock));
                        }

                        if ($revertQty > 0) {
                            \App\Models\InventoryMutation::create([
                                'hotel_id' => $purchase->hotel_id ?: active_hotel_id(),
                                'inventory_id' => $inventory->id,
                                'type' => 'out',
                                'quantity' => $revertQty,
                                'stock_before' => $stockBefore,
                                'stock_after' => (int) $inventory->stock,
                                'notes' => 'PO Deleted: ' . ($purchase->purchase_number ?? '#' . $purchase->id),
                                'reference_type' => Purchase::class,
                                'reference_id' => $purchase->id,
                                'user_id' => auth()->id(),
                            ]);
                        }
                    }
                }
            }

            $purchase->items()->delete();
            $purchase->delete();

            DB::commit();

            return $this->ajaxOrRedirect('Purchase order deleted successfully.', route('purchases.index'));
        } catch (\Exception $e) {
            DB::rollBack();
            if ($this->isAjaxRequest()) return $this->ajaxError('Failed to delete purchase order. Error: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to delete purchase order. Error: ' . $e->getMessage());
        }
    }

    /**
     * Search inventory items for purchase order (Select2 AJAX).
     */
    public function searchInventory(Request $request)
    {
        $term = $request->input('term', '');
        $category = $request->input('category');
        $hotelId = active_hotel_id() ?: 1;

        $items = Inventory::where('is_active', true)
            ->where(function ($q) use ($hotelId) {
                $q->where('hotel_id', $hotelId)->orWhereNull('hotel_id');
            })
            ->when($category && in_array($category, [Inventory::TYPE_PRODUK, Inventory::TYPE_OPS, Inventory::TYPE_OPS_GUDANG], true), function ($q) use ($category) {
                $q->ofType($category);
            })
            ->when($term, function ($q, $term) {
                $q->where('name', 'like', "%{$term}%");
            })
            ->orderBy('name')
            ->limit(30)
            ->get()
            ->map(function ($item) {
                $price = (float) ($item->purchase_price > 0 ? $item->purchase_price : ($item->price_per_unit ?? 0));
                return [
                    'id' => $item->id,
                    'text' => $item->name . ' (' . ($item->unit ?? 'Unit') . ')',
                    'price' => $price,
                    'item_type' => $item->item_type ?? Inventory::TYPE_PRODUK,
                ];
            });

        return response()->json($items);
    }
}
