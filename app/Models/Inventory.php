<?php

namespace App\Models;

use App\Traits\BelongsToHotel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Inventory extends Model
{
    use BelongsToHotel;

    public const TYPE_PRODUK = 'produk';
    public const TYPE_SEWA = 'sewa';
    public const TYPE_OPS = 'ops';
    public const TYPE_OPS_GUDANG = 'ops_gudang';

    public const ITEM_TYPE_LABELS = [
        self::TYPE_PRODUK => 'Produk',
        self::TYPE_SEWA => 'Sewa',
        self::TYPE_OPS => 'Ops',
        self::TYPE_OPS_GUDANG => 'Barang Ops (Ops Gudang)',
    ];

    protected $fillable = [
        'hotel_id',
        'name',
        'image',
        'category_id',
        'item_type',
        'category',
        'stock',
        'min_stock',
        'unit',
        'price_per_unit',
        'purchase_price',
        'is_active',
        'is_refundable',
        'deposit_amount',
    ];

    protected $casts = [
        'stock' => 'integer',
        'min_stock' => 'integer',
        'price_per_unit' => 'decimal:2',
        'purchase_price' => 'decimal:2',
        'is_active' => 'boolean',
        'is_refundable' => 'boolean',
        'deposit_amount' => 'decimal:2',
    ];

    public function inventoryCategory()
    {
        return $this->belongsTo(InventoryCategory::class, 'category_id');
    }

    public function scopeLowStock(Builder $query): Builder
    {
        return $query->whereColumn('stock', '<=', 'min_stock');
    }

    public function scopeProdukOnly(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where('item_type', self::TYPE_PRODUK)->orWhereNull('item_type');
        });
    }

    public function scopeOpsOnly(Builder $query): Builder
    {
        return $query->where('item_type', self::TYPE_OPS);
    }

    public function scopeOpsGudangOnly(Builder $query): Builder
    {
        return $query->where('item_type', self::TYPE_OPS_GUDANG);
    }

    public function scopeOfType(Builder $query, ?string $type): Builder
    {
        if (!$type) {
            return $query;
        }
        if ($type === self::TYPE_PRODUK) {
            return $query->produkOnly()->excludeRental();
        }
        if ($type === self::TYPE_SEWA) {
            return $query->whereNotIn('item_type', [self::TYPE_OPS, self::TYPE_OPS_GUDANG])
                ->rentalOnly();
        }

        return $query->where('item_type', $type);
    }

    public function itemTypeLabel(): string
    {
        return self::ITEM_TYPE_LABELS[$this->item_type ?? self::TYPE_PRODUK] ?? 'Produk';
    }

    public function isOpsItem(): bool
    {
        return in_array($this->item_type, [self::TYPE_OPS, self::TYPE_OPS_GUDANG], true);
    }

    /**
     * Resolve the default warehouse for an item type within a hotel.
     * Ops / Ops Gudang items default to a storage warehouse (Gudang),
     * while regular Produk items default to a display warehouse (Etalase).
     */
    public static function resolveDefaultWarehouse(?int $hotelId, ?string $itemType = null): ?Warehouse
    {
        $hotelId = $hotelId ?: (active_hotel_id() ?: 1);
        $isOps = in_array($itemType, [self::TYPE_OPS, self::TYPE_OPS_GUDANG], true);

        if ($isOps) {
            return Warehouse::where('hotel_id', $hotelId)
                ->where('type', 'storage')
                ->where('is_active', true)
                ->orderBy('id')
                ->first()
                ?? Warehouse::where('hotel_id', $hotelId)
                    ->where('type', 'storage')
                    ->orderBy('id')
                    ->first()
                ?? Warehouse::where('hotel_id', $hotelId)
                    ->where('is_active', true)
                    ->orderBy('id')
                    ->first()
                ?? Warehouse::where('hotel_id', $hotelId)
                    ->orderBy('id')
                    ->first();
        }

        return Warehouse::where('hotel_id', $hotelId)
            ->where('type', 'display')
            ->where('is_active', true)
            ->orderBy('id')
            ->first()
            ?? Warehouse::where('hotel_id', $hotelId)
                ->where('is_active', true)
                ->orderBy('id')
                ->first()
            ?? Warehouse::where('hotel_id', $hotelId)
                ->orderBy('id')
                ->first();
    }

    /**
     * Ensure an Ops/Ops Gudang item's unallocated stock (e.g., from legacy purchases
     * before warehouse tracking was enabled for Ops) is assigned to the default Gudang.
     */
    public function syncOpsWarehouseStock(): bool
    {
        if (!$this->isOpsItem()) {
            return false;
        }

        $defaultWarehouse = static::resolveDefaultWarehouse($this->hotel_id, $this->item_type);
        if (!$defaultWarehouse) {
            return false;
        }

        $currentTotal = (int) $this->warehouseStocks()->sum('stock');
        $unallocated = max(0, (int) $this->stock) - $currentTotal;
        $changed = false;

        if ($unallocated > 0) {
            $stockRow = InventoryWarehouseStock::firstOrCreate(
                ['inventory_id' => $this->id, 'warehouse_id' => $defaultWarehouse->id],
                ['stock' => 0]
            );
            $stockRow->increment('stock', $unallocated);
            $changed = true;
        } elseif (!$this->warehouseStocks()->exists()) {
            InventoryWarehouseStock::firstOrCreate(
                ['inventory_id' => $this->id, 'warehouse_id' => $defaultWarehouse->id],
                ['stock' => 0]
            );
            $changed = true;
        }

        // Remove stale 0-stock display rows on Ops items when a storage warehouse exists
        if ($defaultWarehouse->type !== 'display') {
            $deleted = $this->warehouseStocks()
                ->where('stock', 0)
                ->whereHas('warehouse', fn ($q) => $q->where('type', 'display'))
                ->delete();
            if ($deleted > 0) {
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Deduct quantity across warehouse stock rows, starting from preferred warehouse first,
     * so sum(warehouseStocks.stock) stays in sync with inventories.stock.
     */
    public function deductWarehouseStock(int $quantity, ?int $preferredWarehouseId = null): void
    {
        $remaining = max(0, $quantity);
        if ($remaining === 0) {
            return;
        }

        if ($preferredWarehouseId) {
            $preferred = InventoryWarehouseStock::where('inventory_id', $this->id)
                ->where('warehouse_id', $preferredWarehouseId)
                ->lockForUpdate()
                ->first();

            if ($preferred && $preferred->stock > 0) {
                $take = min((int) $preferred->stock, $remaining);
                $preferred->decrement('stock', $take);
                $remaining -= $take;
            }
        }

        if ($remaining > 0) {
            $otherRows = InventoryWarehouseStock::where('inventory_id', $this->id)
                ->when($preferredWarehouseId, fn ($q) => $q->where('warehouse_id', '!=', $preferredWarehouseId))
                ->where('stock', '>', 0)
                ->orderByDesc('stock')
                ->lockForUpdate()
                ->get();

            foreach ($otherRows as $row) {
                if ($remaining <= 0) {
                    break;
                }
                $take = min((int) $row->stock, $remaining);
                $row->decrement('stock', $take);
                $remaining -= $take;
            }
        }
    }

    public function mutations()
    {
        return $this->hasMany(InventoryMutation::class);
    }

    /**
     * Filter only rental / sewa inventory items (by category or item name).
     */
    public function scopeRentalOnly(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            static::applyRentalConstraint($q);
        });
    }

    /**
     * Exclude rental / sewa inventory items from regular POS inventory lists.
     */
    public function scopeExcludeRental(Builder $query): Builder
    {
        return $query->whereNot(function (Builder $q) {
            static::applyRentalConstraint($q);
        });
    }

    /**
     * Apply the shared SQL predicate identifying a rental inventory item.
     */
    public static function applyRentalConstraint(Builder $query): void
    {
        $query->where('inventories.item_type', self::TYPE_SEWA)
            ->orWhereHas('inventoryCategory', function (Builder $cq) {
                $cq->whereRaw('UPPER(name) = ?', ['SEWA'])
                    ->orWhereRaw('UPPER(name) LIKE ?', ['%RENTAL%'])
                    ->orWhereRaw('UPPER(name) LIKE ?', ['%SEWA%']);
            })
            ->orWhereRaw('UPPER(inventories.name) LIKE ?', ['%SEWA%'])
            ->orWhereRaw('UPPER(inventories.name) LIKE ?', ['%EXTRABED%']);
    }

    /**
     * Determine whether this inventory item is a rental/sewa product.
     */
    public function isRentalItem(): bool
    {
        if (($this->item_type ?? null) === self::TYPE_SEWA) {
            return true;
        }

        $categoryName = strtoupper($this->inventoryCategory?->name ?? '');
        if ($categoryName === 'SEWA' || str_contains($categoryName, 'RENTAL') || str_contains($categoryName, 'SEWA')) {
            return true;
        }

        $itemName = strtoupper($this->name ?? '');

        return str_contains($itemName, 'SEWA') || str_contains($itemName, 'EXTRABED');
    }

    public function warehouses()
    {
        return $this->belongsToMany(Warehouse::class, 'inventory_warehouse_stocks')
            ->withPivot('stock')
            ->withTimestamps();
    }

    public function warehouseStocks()
    {
        return $this->hasMany(InventoryWarehouseStock::class);
    }

    /**
     * Scope: only items that have available stock (> 0) in an active Etalase (display) warehouse
     * of the given hotel. Falls back to stock > 0 only when the hotel has no display warehouse.
     */
    public function scopeInEtalase(Builder $query, ?int $hotelId = null): Builder
    {
        $hotelId = $hotelId ?: (active_hotel_id() ?: 1);
        $hasDisplayWarehouse = Warehouse::withoutGlobalScopes()
            ->where('hotel_id', $hotelId)
            ->where('type', 'display')
            ->where('is_active', true)
            ->exists();

        if (!$hasDisplayWarehouse) {
            return $query->where('stock', '>', 0);
        }

        return $query->whereHas('warehouseStocks', function (Builder $ws) use ($hotelId) {
            $ws->where('stock', '>', 0)
                ->whereHas('warehouse', function (Builder $w) use ($hotelId) {
                    $w->where('hotel_id', $hotelId)
                        ->where('type', 'display')
                        ->where('is_active', true);
                });
        });
    }

    /**
     * Get the stock currently available in active Etalase (display) warehouses for this item.
     * Returns 0 if the item is only stored in Gudang (storage).
     */
    public function etalaseStock(): int
    {
        $hotelId = $this->hotel_id ?: (active_hotel_id() ?: 1);
        $displayWarehouseIds = Warehouse::withoutGlobalScopes()
            ->where('hotel_id', $hotelId)
            ->where('type', 'display')
            ->where('is_active', true)
            ->pluck('id')
            ->all();

        if (empty($displayWarehouseIds)) {
            return max(0, (int) $this->stock);
        }

        if ($this->relationLoaded('warehouseStocks')) {
            return (int) $this->warehouseStocks
                ->filter(fn ($ws) => in_array((int) $ws->warehouse_id, $displayWarehouseIds, true))
                ->sum('stock');
        }

        return (int) InventoryWarehouseStock::where('inventory_id', $this->id)
            ->whereIn('warehouse_id', $displayWarehouseIds)
            ->sum('stock');
    }

    /**
     * Available stock for POS sale validation:
     * - If the hotel has an active display (Etalase) warehouse and this item has any warehouse
     *   stock records, strictly use Etalase stock (Gudang stock cannot be sold directly).
     * - Only falls back to inventories.stock when the hotel has no display warehouse or the item
     *   has no warehouse stock rows at all (legacy/untracked).
     */
    public function availableForSaleStock(): int
    {
        $hotelId = $this->hotel_id ?: (active_hotel_id() ?: 1);
        $hasDisplayWarehouse = Warehouse::withoutGlobalScopes()
            ->where('hotel_id', $hotelId)
            ->where('type', 'display')
            ->where('is_active', true)
            ->exists();

        if (!$hasDisplayWarehouse) {
            return max(0, (int) $this->stock);
        }

        $hasAnyWhStock = $this->relationLoaded('warehouseStocks')
            ? $this->warehouseStocks->isNotEmpty()
            : $this->warehouseStocks()->exists();

        if (!$hasAnyWhStock) {
            return max(0, (int) $this->stock);
        }

        return $this->etalaseStock();
    }

    /**
     * Deduct POS sale quantity strictly from active Etalase (display) warehouse(s)
     * without ever touching Gudang (storage) stock.
     *
     * @throws \Exception when Etalase stock is insufficient.
     */
    public function deductEtalaseStock(int $quantity): self
    {
        if ($quantity <= 0) {
            return $this;
        }

        $hotelId = $this->hotel_id ?: (active_hotel_id() ?: 1);
        $displayWarehouseIds = Warehouse::withoutGlobalScopes()
            ->where('hotel_id', $hotelId)
            ->where('type', 'display')
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $hasAnyWhStock = InventoryWarehouseStock::where('inventory_id', $this->id)->exists();

        if (!empty($displayWarehouseIds) && $hasAnyWhStock) {
            $displayRows = InventoryWarehouseStock::where('inventory_id', $this->id)
                ->whereIn('warehouse_id', $displayWarehouseIds)
                ->orderByDesc('stock')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $availableEtalase = (int) $displayRows->sum('stock');
            if ($availableEtalase < $quantity) {
                throw new \Exception(
                    "Stok {$this->name} di Etalase tidak mencukupi. Tersedia di Etalase: {$availableEtalase}, diminta: {$quantity}."
                );
            }

            $remaining = $quantity;
            foreach ($displayRows as $row) {
                if ($remaining <= 0) {
                    break;
                }
                if ((int) $row->stock <= 0) {
                    continue;
                }
                $take = min((int) $row->stock, $remaining);
                $row->decrement('stock', $take);
                $remaining -= $take;
            }

            $freshStock = (int) $this->fresh()->stock;
            if ($freshStock > 0) {
                $this->decrement('stock', min($freshStock, $quantity));
            }

            return $this->refresh();
        }

        // Fallback when hotel has no display warehouse or item has no warehouse stock rows at all
        if ($this->stock < $quantity) {
            throw new \Exception("Insufficient stock for {$this->name}. Available: {$this->stock}, Requested: {$quantity}");
        }

        $this->decrement('stock', $quantity);

        if (empty($displayWarehouseIds) && $hasAnyWhStock) {
            $this->deductWarehouseStock($quantity);
        }

        return $this->refresh();
    }

    /**
     * Restore POS sale quantity back to the primary Etalase (display) warehouse and total stock.
     */
    public function restoreEtalaseStock(int $quantity): self
    {
        if ($quantity <= 0) {
            return $this;
        }

        $this->increment('stock', $quantity);

        $hotelId = $this->hotel_id ?: (active_hotel_id() ?: 1);
        $displayWarehouse = Warehouse::withoutGlobalScopes()
            ->where('hotel_id', $hotelId)
            ->where('type', 'display')
            ->where('is_active', true)
            ->orderBy('id')
            ->first()
            ?? Warehouse::withoutGlobalScopes()
                ->where('hotel_id', $hotelId)
                ->orderBy('id')
                ->first();

        if ($displayWarehouse && InventoryWarehouseStock::where('inventory_id', $this->id)->exists()) {
            $whStock = InventoryWarehouseStock::firstOrCreate(
                ['inventory_id' => $this->id, 'warehouse_id' => $displayWarehouse->id],
                ['stock' => 0]
            );
            $whStock->increment('stock', $quantity);
        }

        return $this->refresh();
    }
}
