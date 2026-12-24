<?php

namespace App\Http\Controllers;

use App\Models\Inventory;
use App\Models\InventoryMutation;
use App\Models\InventoryWarehouseStock;
use App\Models\Warehouse;
use App\Traits\AjaxResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class OpsInventoryController extends Controller
{
    use AjaxResponse;

    public function indexOps(Request $request)
    {
        return $this->renderIndex($request, Inventory::TYPE_OPS);
    }

    public function indexCleaning(Request $request)
    {
        return $this->renderIndex($request, Inventory::TYPE_OPS_GUDANG);
    }

    public function storeOps(Request $request)
    {
        return $this->storeForScope($request, Inventory::TYPE_OPS);
    }

    public function storeCleaning(Request $request)
    {
        return $this->storeForScope($request, Inventory::TYPE_OPS_GUDANG);
    }

    protected function renderIndex(Request $request, string $scope)
    {
        $hotelId = active_hotel_id() ?: 1;
        $isOps = $scope === Inventory::TYPE_OPS;

        $meta = $isOps ? [
            'scope' => Inventory::TYPE_OPS,
            'title' => 'Barang Ops',
            'subtitle' => 'Stok & mutasi barang operasional harian (tidak masuk kasir POS maupun laporan keuangan).',
            'index_route' => route('ops.items.index'),
            'store_route' => route('ops.items.store'),
            'reason_required_on_out' => true,
            'out_placeholder' => 'Contoh: buat piket / dipakai piket',
            'badge_class' => 'bg-warning-subtle text-warning border border-warning-subtle',
        ] : [
            'scope' => Inventory::TYPE_OPS_GUDANG,
            'title' => 'Gudang Alat Kebersihan (Ops)',
            'subtitle' => 'Stok & mutasi alat kebersihan operasional (penambahan & pengurangan; alasan opsional).',
            'index_route' => route('ops.cleaning.index'),
            'store_route' => route('ops.cleaning.store'),
            'reason_required_on_out' => false,
            'out_placeholder' => 'Alasan pengurangan (opsional), misal: rusak / dipakai kamar',
            'badge_class' => 'bg-info-subtle text-info border border-info-subtle',
        ];

        $itemsQuery = Inventory::where('hotel_id', $hotelId)
            ->ofType($scope)
            ->with('warehouseStocks.warehouse:id,name,type')
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%' . $request->search . '%'))
            ->orderBy('name');

        $items = $itemsQuery->get();

        $anySynced = false;
        foreach ($items as $item) {
            if ($item->syncOpsWarehouseStock()) {
                $anySynced = true;
            }
        }
        if ($anySynced) {
            $items->load('warehouseStocks.warehouse:id,name,type');
        }

        $warehouses = Warehouse::where('hotel_id', $hotelId)
            ->where('is_active', true)
            ->orderByRaw("CASE WHEN type = 'storage' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get();
        $defaultWarehouseId = Inventory::resolveDefaultWarehouse($hotelId, $scope)?->id;

        $summary = [
            'total_items' => $items->count(),
            'total_stock' => (int) $items->sum('stock'),
            'low_stock' => $items->filter(fn ($i) => $i->min_stock > 0 && $i->stock <= $i->min_stock)->count(),
        ];

        $itemIds = Inventory::where('hotel_id', $hotelId)
            ->ofType($scope)
            ->pluck('id');

        $mutations = InventoryMutation::with(['inventory:id,name,unit', 'user:id,name'])
            ->whereIn('inventory_id', $itemIds)
            ->when($request->filled('mutation_item_id'), fn ($q) => $q->where('inventory_id', $request->mutation_item_id))
            ->when($request->filled('mutation_type'), fn ($q) => $q->where('type', $request->mutation_type))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $isAdmin = $this->isAdminUser();

        return view('ops.inventory.index', compact('items', 'mutations', 'summary', 'meta', 'isAdmin', 'warehouses', 'defaultWarehouseId'));
    }

    protected function storeForScope(Request $request, string $scope)
    {
        $this->ensureAdmin('Hanya Admin yang dapat menambah barang.');

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'unit' => 'nullable|string|max:50',
            'stock' => 'nullable|integer|min:0',
            'min_stock' => 'nullable|integer|min:0',
            'purchase_price' => 'nullable|numeric|min:0',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'notes' => 'nullable|string|max:500',
        ]);

        $hotelId = active_hotel_id() ?: 1;
        $initialStock = (int) ($validated['stock'] ?? 0);
        $unit = trim((string) ($validated['unit'] ?? '')) ?: 'pcs';
        $redirectUrl = $scope === Inventory::TYPE_OPS
            ? route('ops.items.index')
            : route('ops.cleaning.index');

        try {
            $item = DB::transaction(function () use ($validated, $hotelId, $scope, $initialStock, $unit) {
                $item = Inventory::create([
                    'hotel_id' => $hotelId,
                    'name' => trim($validated['name']),
                    'item_type' => $scope,
                    'category_id' => null,
                    'category' => 'supply',
                    'stock' => $initialStock,
                    'min_stock' => (int) ($validated['min_stock'] ?? 0),
                    'unit' => $unit,
                    'purchase_price' => (float) ($validated['purchase_price'] ?? 0),
                    'price_per_unit' => 0,
                    'is_active' => true,
                    'is_refundable' => false,
                    'deposit_amount' => 0,
                ]);

                $targetWarehouseId = !empty($validated['warehouse_id'])
                    ? (int) $validated['warehouse_id']
                    : Inventory::resolveDefaultWarehouse($hotelId, $scope)?->id;

                if ($targetWarehouseId) {
                    InventoryWarehouseStock::firstOrCreate(
                        ['inventory_id' => $item->id, 'warehouse_id' => $targetWarehouseId],
                        ['stock' => 0]
                    )->update(['stock' => $initialStock]);
                }

                if ($initialStock > 0) {
                    InventoryMutation::create([
                        'hotel_id' => $hotelId,
                        'inventory_id' => $item->id,
                        'user_id' => Auth::id(),
                        'type' => 'in',
                        'quantity' => $initialStock,
                        'stock_before' => 0,
                        'stock_after' => $initialStock,
                        'notes' => trim((string) ($validated['notes'] ?? '')) ?: 'Stok awal',
                    ]);
                }

                return $item;
            });

            return $this->ajaxOrRedirect('Barang berhasil ditambahkan.', $redirectUrl, $item, 201);
        } catch (\Exception $e) {
            if ($this->isAjaxRequest()) {
                return $this->ajaxError($e->getMessage());
            }
            return redirect()->back()->with('error', $e->getMessage())->withInput();
        }
    }

    public function update(Request $request, Inventory $inventory)
    {
        $this->ensureAdmin('Hanya Admin yang dapat mengedit barang.');
        $this->ensureOpsItem($inventory);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'unit' => 'nullable|string|max:50',
            'min_stock' => 'nullable|integer|min:0',
            'purchase_price' => 'nullable|numeric|min:0',
        ]);

        $inventory->update([
            'name' => trim($validated['name']),
            'unit' => trim((string) ($validated['unit'] ?? '')) ?: ($inventory->unit ?: 'pcs'),
            'min_stock' => (int) ($validated['min_stock'] ?? 0),
            'purchase_price' => (float) ($validated['purchase_price'] ?? 0),
        ]);

        $redirectUrl = $inventory->item_type === Inventory::TYPE_OPS
            ? route('ops.items.index')
            : route('ops.cleaning.index');

        return $this->ajaxOrRedirect('Barang berhasil diperbarui.', $redirectUrl, $inventory);
    }

    public function destroy(Inventory $inventory)
    {
        $this->ensureAdmin('Hanya Admin yang dapat menghapus barang.');
        $this->ensureOpsItem($inventory);

        $redirectUrl = $inventory->item_type === Inventory::TYPE_OPS
            ? route('ops.items.index')
            : route('ops.cleaning.index');

        $inventory->delete();

        return $this->ajaxOrRedirect('Barang berhasil dihapus.', $redirectUrl);
    }

    public function mutate(Request $request, Inventory $inventory)
    {
        $this->ensureOpsItem($inventory);

        $isOps = $inventory->item_type === Inventory::TYPE_OPS;
        $user = Auth::user();
        $requiredPerm = $isOps ? 'ops.items' : 'ops.cleaning-warehouse';
        if (!$this->isAdminUser() && (!$user || (!$user->can('manage ops') && !$user->can($requiredPerm)))) {
            abort(403, 'Anda tidak memiliki izin untuk mengakses mutasi ini.');
        }

        $type = $request->input('type');
        if ($type === 'in' && !$this->isAdminUser()) {
            if ($this->isAjaxRequest()) {
                return $this->ajaxError('Hanya Admin yang dapat menambah stok barang.', null, 403);
            }
            abort(403, 'Hanya Admin yang dapat menambah stok barang.');
        }

        $requireReason = $isOps && $type === 'out';

        $validated = $request->validate([
            'type' => 'required|in:in,out',
            'quantity' => 'required|integer|min:1',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'reason' => ($requireReason ? 'required' : 'nullable') . '|string|max:500',
        ], [
            'reason.required' => 'Alasan/keterangan pengurangan wajib diisi (misal: buat piket).',
        ]);

        $redirectUrl = $isOps
            ? route('ops.items.index')
            : route('ops.cleaning.index');

        try {
            $mutation = DB::transaction(function () use ($inventory, $validated) {
                $locked = Inventory::whereKey($inventory->id)->lockForUpdate()->firstOrFail();
                $locked->syncOpsWarehouseStock();

                $stockBefore = (int) $locked->stock;
                $qty = (int) $validated['quantity'];
                $targetWarehouseId = !empty($validated['warehouse_id'])
                    ? (int) $validated['warehouse_id']
                    : Inventory::resolveDefaultWarehouse($locked->hotel_id, $locked->item_type)?->id;

                if ($validated['type'] === 'out') {
                    if ($stockBefore < $qty) {
                        throw new \Exception("Stok {$locked->name} tidak mencukupi. Tersedia: {$stockBefore} {$locked->unit}");
                    }
                    $stockAfter = $stockBefore - $qty;
                } else {
                    $stockAfter = $stockBefore + $qty;
                }

                $locked->stock = $stockAfter;
                $locked->save();

                if ($targetWarehouseId) {
                    if ($validated['type'] === 'in') {
                        InventoryWarehouseStock::firstOrCreate(
                            ['inventory_id' => $locked->id, 'warehouse_id' => $targetWarehouseId],
                            ['stock' => 0]
                        )->increment('stock', $qty);
                    } else {
                        $locked->deductWarehouseStock($qty, $targetWarehouseId);
                    }
                }

                return InventoryMutation::create([
                    'hotel_id' => $locked->hotel_id ?: (active_hotel_id() ?: 1),
                    'inventory_id' => $locked->id,
                    'user_id' => Auth::id(),
                    'type' => $validated['type'],
                    'quantity' => $qty,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'notes' => trim((string) ($validated['reason'] ?? '')) ?: null,
                ]);
            });

            $label = $validated['type'] === 'out' ? 'Pengurangan' : 'Penambahan';

            return $this->ajaxOrRedirect("{$label} stok berhasil dicatat.", $redirectUrl, $mutation);
        } catch (\Exception $e) {
            if ($this->isAjaxRequest()) {
                return $this->ajaxError($e->getMessage());
            }
            return redirect()->back()->with('error', $e->getMessage())->withInput();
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

    protected function ensureAdmin(string $message = 'Hanya Admin yang diizinkan melakukan aksi ini.'): void
    {
        if (!$this->isAdminUser()) {
            abort(403, $message);
        }
    }

    protected function ensureOpsItem(Inventory $inventory): void
    {
        if (!in_array($inventory->item_type, [Inventory::TYPE_OPS, Inventory::TYPE_OPS_GUDANG], true)) {
            abort(404, 'Barang bukan termasuk item Operasional.');
        }
    }
}
