<?php

namespace App\Http\Controllers;

use App\Models\Inventory;
use App\Models\InventoryCategory;
use App\Models\InventoryMutation;
use App\Traits\AjaxResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class InventoryController extends Controller
{
    use \App\Traits\AjaxResponse;

    public function index(Request $request)
    {
        $query = Inventory::with(['inventoryCategory:id,name'])
            ->select('id', 'name', 'category_id', 'item_type', 'stock', 'min_stock', 'unit', 'price_per_unit', 'purchase_price', 'is_active');

        if ($request->filled('search')) {
            $query->where('name', 'like', '%'.$request->search.'%');
        }

        if ($request->filled('category')) {
            $query->where('category_id', $request->category);
        }

        if ($request->filled('item_type')) {
            $query->ofType($request->item_type);
        }

        $inventories = $query->latest()->paginate(15);
        $categories = InventoryCategory::where('is_active', true)->orderBy('name')->get();

        $totalsBase = Inventory::where('hotel_id', active_hotel_id())
            ->when($request->filled('item_type'), fn($q) => $q->ofType($request->item_type));

        $totals = (object) [
            'stock' => (clone $totalsBase)->sum('stock'),
            'min_stock' => (clone $totalsBase)->sum('min_stock'),
            'count' => (clone $totalsBase)->count(),
        ];

        $isAdmin = $this->isAdminUser();

        return view('pos.inventory.index', compact('inventories', 'categories', 'totals', 'isAdmin'));
    }

    public function create()
    {
        $categories = InventoryCategory::where('is_active', true)->orderBy('name')->get();

        return view('pos.inventory.create', compact('categories'));
    }

    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'item_type' => 'nullable|in:produk,sewa,ops,ops_gudang',
                'category_id' => 'nullable|exists:inventory_categories,id',
                'stock' => 'required|integer|min:0',
                'min_stock' => 'required|integer|min:0',
                'unit' => 'required|string|max:50',
                'purchase_price' => 'nullable|numeric|min:0',
                'price_per_unit' => 'nullable|numeric|min:0',
                'is_active' => 'nullable',
                'is_refundable' => 'nullable',
                'deposit_amount' => 'nullable|numeric|min:0',
                'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            ]);

            return \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $request) {
                $itemType = $validated['item_type'] ?? Inventory::TYPE_PRODUK;
                $validated['item_type'] = $itemType;
                $validated['category'] = in_array($itemType, [Inventory::TYPE_PRODUK, Inventory::TYPE_SEWA], true) ? 'amenity' : 'supply';
                $validated['purchase_price'] = $validated['purchase_price'] ?? 0;
                $validated['price_per_unit'] = $validated['price_per_unit'] ?? 0;
                $validated['is_active'] = $request->has('is_active');
                $validated['is_refundable'] = $request->has('is_refundable');
                $validated['deposit_amount'] = $validated['deposit_amount'] ?: 0;
                
                // Add hotel_id explicitly just in case, although trait should handle it
                $validated['hotel_id'] = active_hotel_id();

                // Handle image upload
                if ($request->hasFile('image')) {
                    $validated['image'] = $request->file('image')->store('inventory', 'public');
                } else {
                    unset($validated['image']);
                }

                $inventory = Inventory::create($validated);

                if ($validated['stock'] > 0) {
                    InventoryMutation::create([
                        'hotel_id' => active_hotel_id(),
                        'inventory_id' => $inventory->id,
                        'user_id' => Auth::id(),
                        'type' => 'in',
                        'quantity' => $validated['stock'],
                        'stock_before' => 0,
                        'stock_after' => (int) $validated['stock'],
                        'notes' => 'Initial stock',
                    ]);

                    if (in_array($itemType, [Inventory::TYPE_PRODUK, Inventory::TYPE_OPS, Inventory::TYPE_OPS_GUDANG], true)) {
                        $defaultWarehouse = Inventory::resolveDefaultWarehouse($validated['hotel_id'], $itemType);
                        if ($defaultWarehouse) {
                            \App\Models\InventoryWarehouseStock::create([
                                'inventory_id' => $inventory->id,
                                'warehouse_id' => $defaultWarehouse->id,
                                'stock' => $validated['stock'],
                            ]);
                        }
                    }
                }

                return $this->ajaxOrRedirect('Inventory created successfully.', route('inventory.index'), $inventory, 201);
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            if ($this->isAjaxRequest()) return $this->ajaxError('Validation failed', $e->errors());
            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            if ($this->isAjaxRequest()) return $this->ajaxError('Failed to create inventory: ' . $e->getMessage());
            return back()->with('error', 'Failed to create inventory: ' . $e->getMessage())->withInput();
        }
    }

    public function show(Inventory $inventory)
    {
        if ($inventory->isOpsItem()) {
            $inventory->syncOpsWarehouseStock();
        }

        $inventory->load(['inventoryCategory', 'warehouseStocks.warehouse']);
        $hotelId = active_hotel_id() ?: ($inventory->hotel_id ?? 1);
        $warehouses = \App\Models\Warehouse::where('hotel_id', $hotelId)
            ->orderByRaw($inventory->isOpsItem()
                ? "CASE WHEN type = 'storage' THEN 0 ELSE 1 END"
                : "CASE WHEN type = 'display' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get();
        $defaultWarehouseId = Inventory::resolveDefaultWarehouse($hotelId, $inventory->item_type)?->id;
        $mutations = InventoryMutation::where('inventory_id', $inventory->id)
            ->with('user')
            ->latest()
            ->paginate(20);

        $isAdmin = $this->isAdminUser();

        return view('pos.inventory.show', compact('inventory', 'mutations', 'warehouses', 'defaultWarehouseId', 'isAdmin'));
    }

    public function edit(Inventory $inventory)
    {
        if (!$this->isAdminUser()) {
            abort(403, 'Hanya Admin yang dapat mengedit POS Inventory.');
        }

        $categories = InventoryCategory::where('is_active', true)->orderBy('name')->get();

        return view('pos.inventory.edit', compact('inventory', 'categories'));
    }

    public function update(Request $request, Inventory $inventory)
    {
        if (!$this->isAdminUser()) {
            if ($this->isAjaxRequest()) {
                return $this->ajaxError('Hanya Admin yang dapat mengedit POS Inventory.', null, 403);
            }
            abort(403, 'Hanya Admin yang dapat mengedit POS Inventory.');
        }

        try {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'item_type' => 'nullable|in:produk,sewa,ops,ops_gudang',
                'category_id' => 'nullable|exists:inventory_categories,id',
                'stock' => 'required|integer|min:0',
                'min_stock' => 'required|integer|min:0',
                'unit' => 'required|string|max:50',
                'price_per_unit' => 'nullable|numeric|min:0',
                'purchase_price' => 'nullable|numeric|min:0',
                'is_active' => 'nullable',
                'is_refundable' => 'nullable',
                'deposit_amount' => 'nullable|numeric|min:0',
                'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            ]);

            $oldStock = $inventory->stock;
            $newStock = (int)$validated['stock'];

            $validated['item_type'] = $validated['item_type'] ?? ($inventory->item_type ?? Inventory::TYPE_PRODUK);
            $validated['is_active'] = $request->has('is_active');
            $validated['is_refundable'] = $request->has('is_refundable');
            $validated['deposit_amount'] = $validated['deposit_amount'] ?: 0;
            $validated['purchase_price'] = $validated['purchase_price'] ?? 0;
            $validated['price_per_unit'] = $validated['price_per_unit'] ?? 0;

            // Handle image upload
            if ($request->hasFile('image')) {
                // Delete old image if exists
                if ($inventory->image && \Illuminate\Support\Facades\Storage::disk('public')->exists($inventory->image)) {
                    \Illuminate\Support\Facades\Storage::disk('public')->delete($inventory->image);
                }
                $validated['image'] = $request->file('image')->store('inventory', 'public');
            } else {
                unset($validated['image']);
            }
            
            $inventory->update($validated);

            if ($newStock != $oldStock) {
                $diff = $newStock - $oldStock;
                InventoryMutation::create([
                    'hotel_id' => $inventory->hotel_id,
                    'inventory_id' => $inventory->id,
                    'user_id' => Auth::id(),
                    'type' => $diff > 0 ? 'in' : 'out',
                    'quantity' => abs($diff),
                    'stock_before' => $oldStock,
                    'stock_after' => $newStock,
                    'notes' => 'Stock adjustment via edit',
                ]);

                if (in_array($inventory->item_type, [Inventory::TYPE_PRODUK, Inventory::TYPE_OPS, Inventory::TYPE_OPS_GUDANG], true)) {
                    if ($inventory->isOpsItem()) {
                        $inventory->syncOpsWarehouseStock();
                    }
                    $defaultWarehouse = Inventory::resolveDefaultWarehouse($inventory->hotel_id, $inventory->item_type);
                    if ($defaultWarehouse) {
                        if ($diff > 0) {
                            $stockObj = \App\Models\InventoryWarehouseStock::firstOrCreate([
                                'inventory_id' => $inventory->id,
                                'warehouse_id' => $defaultWarehouse->id,
                            ], ['stock' => 0]);
                            $stockObj->increment('stock', $diff);
                        } else {
                            $inventory->deductWarehouseStock(abs($diff), $defaultWarehouse->id);
                        }
                    }
                }
            }

            return $this->ajaxOrRedirect('Inventory updated successfully.', route('inventory.index'), $inventory);
        } catch (\Illuminate\Validation\ValidationException $e) {
            if ($this->isAjaxRequest()) return $this->ajaxError('Validation failed', $e->errors());
            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            if ($this->isAjaxRequest()) return $this->ajaxError('Error: ' . $e->getMessage());
            return back()->with('error', 'Error: ' . $e->getMessage())->withInput();
        }
    }

    public function destroy(Inventory $inventory)
    {
        if (!$this->isAdminUser()) {
            if ($this->isAjaxRequest()) {
                return $this->ajaxError('Hanya Admin yang dapat menghapus POS Inventory.', null, 403);
            }
            abort(403, 'Hanya Admin yang dapat menghapus POS Inventory.');
        }

        try {
            $inventory->delete();
            return $this->ajaxOrRedirect('Inventory deleted successfully.', route('inventory.index'));
        } catch (\Exception $e) {
            if ($this->isAjaxRequest()) return $this->ajaxError($e->getMessage());
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Quick-create an inventory item via AJAX (used by Purchase Order popup modal).
     * Initial stock starts at 0 because stock is added when the Purchase is received.
     */
    public function quickStore(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'item_type' => 'required|in:produk,sewa,ops,ops_gudang',
            'category_id' => 'nullable|exists:inventory_categories,id',
            'unit' => 'nullable|string|max:50',
            'purchase_price' => 'nullable|numeric|min:0',
            'price_per_unit' => 'nullable|numeric|min:0',
            'min_stock' => 'nullable|integer|min:0',
        ]);

        $hotelId = active_hotel_id() ?: 1;
        $itemType = $validated['item_type'];
        $unit = trim((string) ($validated['unit'] ?? '')) ?: 'pcs';
        $purchasePrice = (float) ($validated['purchase_price'] ?? 0);
        $sellingPrice = in_array($itemType, [Inventory::TYPE_PRODUK, Inventory::TYPE_SEWA], true) ? (float) ($validated['price_per_unit'] ?? 0) : 0;

        $inventory = Inventory::create([
            'hotel_id' => $hotelId,
            'name' => trim($validated['name']),
            'item_type' => $itemType,
            'category_id' => $validated['category_id'] ?? null,
            'category' => in_array($itemType, [Inventory::TYPE_PRODUK, Inventory::TYPE_SEWA], true) ? 'amenity' : 'supply',
            'stock' => 0,
            'min_stock' => (int) ($validated['min_stock'] ?? 0),
            'unit' => $unit,
            'purchase_price' => $purchasePrice,
            'price_per_unit' => $sellingPrice,
            'is_active' => true,
            'is_refundable' => false,
            'deposit_amount' => 0,
        ]);

        $displayPrice = $purchasePrice > 0 ? $purchasePrice : $sellingPrice;

        return response()->json([
            'success' => true,
            'message' => 'Barang berhasil ditambahkan.',
            'item' => [
                'id' => $inventory->id,
                'name' => $inventory->name,
                'text' => $inventory->name . ' (' . $inventory->unit . ')',
                'price' => $displayPrice,
                'purchase_price' => $purchasePrice,
                'price_per_unit' => $sellingPrice,
                'unit' => $inventory->unit,
                'item_type' => $inventory->item_type,
            ],
        ], 201);
    }

    public function mutation(Request $request, Inventory $inventory)
    {
        try {
            $validated = $request->validate([
                'type' => 'required|in:in,out,adjustment,transfer',
                'quantity' => 'required|integer|min:1',
                'notes' => 'nullable|string|max:500',
                'warehouse_id' => 'nullable|exists:warehouses,id',
                'from_warehouse_id' => 'required_if:type,transfer|nullable|exists:warehouses,id',
                'to_warehouse_id' => 'required_if:type,transfer|nullable|exists:warehouses,id|different:from_warehouse_id',
            ]);

            return \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $inventory) {
                if ($inventory->isOpsItem()) {
                    $inventory->syncOpsWarehouseStock();
                }

                if ($validated['type'] === 'transfer') {
                    $fromWh = \App\Models\Warehouse::findOrFail($validated['from_warehouse_id']);
                    $toWh = \App\Models\Warehouse::findOrFail($validated['to_warehouse_id']);

                    $sourceStock = \App\Models\InventoryWarehouseStock::where('inventory_id', $inventory->id)
                        ->where('warehouse_id', $fromWh->id)
                        ->lockForUpdate()
                        ->first();

                    if (!$sourceStock) {
                        $hasAnyWarehouseStock = \App\Models\InventoryWarehouseStock::where('inventory_id', $inventory->id)->exists();
                        $defaultWhId = Inventory::resolveDefaultWarehouse($inventory->hotel_id, $inventory->item_type)?->id;
                        $initialStock = (!$hasAnyWarehouseStock && $fromWh->id === $defaultWhId)
                            ? max(0, (int) $inventory->stock)
                            : 0;

                        $sourceStock = \App\Models\InventoryWarehouseStock::create([
                            'inventory_id' => $inventory->id,
                            'warehouse_id' => $fromWh->id,
                            'stock' => $initialStock,
                        ]);
                    }

                    if ($sourceStock->stock < $validated['quantity']) {
                        throw new \Exception("Stok {$inventory->name} tidak mencukupi di {$fromWh->name}. Tersedia: {$sourceStock->stock}");
                    }

                    $sourceStock->decrement('stock', $validated['quantity']);

                    $targetStock = \App\Models\InventoryWarehouseStock::firstOrCreate([
                        'inventory_id' => $inventory->id,
                        'warehouse_id' => $toWh->id,
                    ], ['stock' => 0]);

                    $targetStock->increment('stock', $validated['quantity']);

                    $transfer = \App\Models\WarehouseTransfer::create([
                        'from_warehouse_id' => $fromWh->id,
                        'to_warehouse_id' => $toWh->id,
                        'status' => 'completed',
                        'transfer_date' => now(),
                        'created_by' => Auth::id() ?? auth()->id(),
                        'notes' => $validated['notes'],
                    ]);

                    \App\Models\WarehouseTransferItem::create([
                        'warehouse_transfer_id' => $transfer->id,
                        'inventory_id' => $inventory->id,
                        'quantity' => $validated['quantity'],
                    ]);

                    $mutation = InventoryMutation::create([
                        'hotel_id' => active_hotel_id() ?: ($inventory->hotel_id ?? 1),
                        'inventory_id' => $inventory->id,
                        'user_id' => Auth::id() ?? auth()->id(),
                        'type' => 'transfer',
                        'quantity' => $validated['quantity'],
                        'stock_before' => (int) $inventory->stock,
                        'stock_after' => (int) $inventory->stock,
                        'notes' => "Mutasi dari {$fromWh->name} ke {$toWh->name}" . ($validated['notes'] ? " - {$validated['notes']}" : ''),
                        'reference_type' => \App\Models\WarehouseTransfer::class,
                        'reference_id' => $transfer->id,
                    ]);

                    return $this->ajaxOrRedirect('Mutasi stok berhasil disimpan.', route('inventory.show', $inventory), $mutation);
                }

                $oldStock = (int) $inventory->stock;

                if ($validated['type'] === 'in') {
                    $inventory->stock += $validated['quantity'];
                } elseif ($validated['type'] === 'out') {
                    if ($inventory->stock < $validated['quantity']) {
                        $errorMessage = 'Insufficient stock.';
                        if ($this->isAjaxRequest()) {
                            return $this->ajaxError($errorMessage);
                        }
                        return back()->with('error', $errorMessage);
                    }
                    $inventory->stock -= $validated['quantity'];
                } else {
                    $inventory->stock = $validated['quantity'];
                }

                $inventory->save();

                $hotelId = active_hotel_id() ?: ($inventory->hotel_id ?? 1);
                $targetWarehouseId = !empty($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null;
                if (!$targetWarehouseId) {
                    $targetWarehouseId = Inventory::resolveDefaultWarehouse($hotelId, $inventory->item_type)?->id;
                }

                $targetWhName = '';
                if ($targetWarehouseId) {
                    $targetWarehouse = \App\Models\Warehouse::find($targetWarehouseId);
                    if ($validated['type'] === 'in') {
                        $stockObj = \App\Models\InventoryWarehouseStock::firstOrCreate([
                            'inventory_id' => $inventory->id,
                            'warehouse_id' => $targetWarehouseId,
                        ], ['stock' => 0]);
                        $stockObj->increment('stock', $validated['quantity']);
                    } elseif ($validated['type'] === 'out') {
                        $inventory->deductWarehouseStock((int) $validated['quantity'], $targetWarehouseId);
                    } else {
                        $diff = (int) $inventory->stock - $oldStock;
                        if ($diff > 0) {
                            $stockObj = \App\Models\InventoryWarehouseStock::firstOrCreate([
                                'inventory_id' => $inventory->id,
                                'warehouse_id' => $targetWarehouseId,
                            ], ['stock' => 0]);
                            $stockObj->increment('stock', $diff);
                        } elseif ($diff < 0) {
                            $inventory->deductWarehouseStock(abs($diff), $targetWarehouseId);
                        }
                    }
                    $targetWhName = " (" . ($targetWarehouse->name ?? 'Gudang') . ")";
                }

                $mutation = InventoryMutation::create([
                    'hotel_id' => $hotelId,
                    'inventory_id' => $inventory->id,
                    'user_id' => Auth::id() ?? auth()->id(),
                    'type' => $validated['type'],
                    'quantity' => $validated['type'] === 'adjustment' ? $validated['quantity'] : abs($inventory->stock - $oldStock),
                    'stock_before' => $oldStock,
                    'stock_after' => (int) $inventory->stock,
                    'notes' => trim(($validated['notes'] ?? '') . $targetWhName),
                ]);

                return $this->ajaxOrRedirect('Mutation recorded successfully.', route('inventory.show', $inventory), $mutation);
            });
        } catch (\Exception $e) {
            if ($this->isAjaxRequest()) {
                return $this->ajaxError('Failed to record mutation: ' . $e->getMessage());
            }
            return back()->with('error', 'Failed to record mutation: ' . $e->getMessage());
        }
    }

    // Category CRUD
    public function categoriesIndex(Request $request)
    {
        $query = InventoryCategory::query();

        if ($request->filled('search')) {
            $query->where('name', 'like', '%'.$request->search.'%');
        }

        $categories = $query->latest()->paginate(15);

        return view('pos.inventory.categories', compact('categories'));
    }

    public function categoriesStore(Request $request)
    {
        try {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
            ]);

            $category = InventoryCategory::create([
                'name' => $validated['name'],
                'hotel_id' => active_hotel_id(),
                'is_active' => true
            ]);

            return $this->ajaxOrRedirect('Category created successfully.', route('inventory.categories.index'), $category, 201);
        } catch (\Exception $e) {
            if ($this->isAjaxRequest()) return $this->ajaxError('Failed to create category: ' . $e->getMessage());
            return back()->with('error', 'Failed to create category: ' . $e->getMessage());
        }
    }

    public function categoriesUpdate(Request $request, InventoryCategory $category)
    {
        try {
            $validated = $request->validate([
                'name' => 'required|string|max:255|unique:inventory_categories,name,'.$category->id,
            ]);

            $category->update($validated);

            return $this->ajaxOrRedirect('Category updated.', route('inventory.categories.index'), $category);
        } catch (\Exception $e) {
            if ($this->isAjaxRequest()) return $this->ajaxError('Failed to update category: ' . $e->getMessage());
            return back()->with('error', 'Failed to update category: ' . $e->getMessage());
        }
    }

    public function categoriesDestroy(InventoryCategory $category)
    {
        try {
            $category->delete();
            return $this->ajaxOrRedirect('Category deleted.', route('inventory.categories.index'));
        } catch (\Exception $e) {
            if ($this->isAjaxRequest()) return $this->ajaxError($e->getMessage());
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    protected function isAdminUser(): bool
    {
        $user = Auth::user();
        if (!$user) {
            return false;
        }

        $roleNames = $user->getRoleNames()->map(fn ($r) => strtolower(trim((string) $r)))->all();

        return !empty(array_intersect($roleNames, ['admin', 'super admin', 'super-admin', 'super_admin']));
    }
}
