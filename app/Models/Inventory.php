<?php

namespace App\Models;

use App\Traits\BelongsToHotel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Inventory extends Model
{
    use BelongsToHotel;

    protected $fillable = [
        'name',
        'image',
        'category_id',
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
        $query->whereHas('inventoryCategory', function (Builder $cq) {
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
}
