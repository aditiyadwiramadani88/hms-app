<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\BelongsToHotel;

class Purchase extends Model
{
    use HasFactory, BelongsToHotel;

    public const CATEGORY_PRODUK = 'produk';
    public const CATEGORY_OPS = 'ops';
    public const CATEGORY_OPS_GUDANG = 'ops_gudang';

    public const CATEGORY_LABELS = [
        self::CATEGORY_PRODUK => 'Produk',
        self::CATEGORY_OPS => 'Ops',
        self::CATEGORY_OPS_GUDANG => 'Ops Gudang',
    ];

    protected $fillable = [
        'hotel_id',
        'supplier_id',
        'category',
        'user_id',
        'purchase_number',
        'total_amount',
        'status',
        'purchase_date',
        'warehouse_id',
    ];

    protected $casts = [
        'purchase_date' => 'date',
    ];

    public function categoryLabel(): string
    {
        return self::CATEGORY_LABELS[$this->category ?? self::CATEGORY_PRODUK] ?? 'Produk';
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function items()
    {
        return $this->hasMany(PurchaseItem::class);
    }
}
