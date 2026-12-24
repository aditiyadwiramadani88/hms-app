<?php

namespace App\Console\Commands;

use App\Models\Inventory;
use App\Models\InventoryWarehouseStock;
use App\Models\Purchase;
use App\Models\Warehouse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncInventoryWarehouseStock extends Command
{
    protected $signature = 'inventory:sync-warehouse-stock
        {--dry-run : Hanya tampilkan perubahan tanpa menyimpan ke database}
        {--hotel= : Filter berdasarkan hotel_id tertentu}
        {--warehouse= : Paksa target warehouse_id tertentu (Gudang tujuan)}
        {--inventory= : Proses hanya satu inventory_id tertentu (misal --inventory=216)}
        {--type=all : Tipe item yang diproses: ops, produk, atau all}
        {--move-ops-etalase : Pindahkan juga stok Ops/Ops Gudang yang terlanjur ada di Etalase ke Gudang}';

    protected $description = 'Sinkronisasi dan rekonsiliasi stok inventori (terutama Barang Ops & PO lama) agar stok yang belum teralokasi masuk ke Gudang default dan membersihkan baris ETALASE: 0.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $hotelOption = $this->option('hotel') ? (int) $this->option('hotel') : null;
        $warehouseOption = $this->option('warehouse') ? (int) $this->option('warehouse') : null;
        $inventoryOption = $this->option('inventory') ? (int) $this->option('inventory') : null;
        $typeOption = strtolower((string) ($this->option('type') ?: 'all'));
        $moveOpsEtalase = (bool) $this->option('move-ops-etalase');

        if (!in_array($typeOption, ['all', 'ops', 'produk'], true)) {
            $this->error("Nilai --type tidak valid: {$typeOption}. Gunakan: all, ops, atau produk.");
            return Command::FAILURE;
        }

        $forcedWarehouse = null;
        if ($warehouseOption) {
            $forcedWarehouse = Warehouse::withoutGlobalScopes()->find($warehouseOption);
            if (!$forcedWarehouse) {
                $this->error("Warehouse dengan ID #{$warehouseOption} tidak ditemukan.");
                return Command::FAILURE;
            }
        }

        // 1. Backfill received Purchases without warehouse_id
        $purchasesQuery = Purchase::withoutGlobalScopes()
            ->where('status', 'received')
            ->whereNull('warehouse_id');

        if ($hotelOption) {
            $purchasesQuery->where('hotel_id', $hotelOption);
        }
        if ($typeOption === 'ops') {
            $purchasesQuery->whereIn('category', [Purchase::CATEGORY_OPS, Purchase::CATEGORY_OPS_GUDANG]);
        } elseif ($typeOption === 'produk') {
            $purchasesQuery->where(function ($q) {
                $q->where('category', Purchase::CATEGORY_PRODUK)->orWhereNull('category');
            });
        }
        if ($inventoryOption) {
            $purchasesQuery->whereHas('items', fn ($q) => $q->where('inventory_id', $inventoryOption));
        }

        $purchases = $purchasesQuery->orderBy('id')->get();
        $purchasesUpdated = 0;

        foreach ($purchases as $purchase) {
            $targetWh = $this->resolveTargetWarehouse((int) $purchase->hotel_id, Inventory::TYPE_OPS, $forcedWarehouse);
            if (!$targetWh) {
                $this->warn("Skip PO #{$purchase->id} ({$purchase->purchase_number}): tidak ada gudang untuk hotel #{$purchase->hotel_id}.");
                continue;
            }

            $this->line(($dryRun ? '[DRY RUN] ' : '') . "PO #{$purchase->id} ({$purchase->purchase_number}, {$purchase->category}) -> set warehouse_id = {$targetWh->id} ({$targetWh->name})");

            if (!$dryRun) {
                $purchase->update(['warehouse_id' => $targetWh->id]);
            }
            $purchasesUpdated++;
        }

        // 2. Reconcile Inventory warehouse stocks
        $invQuery = Inventory::withoutGlobalScopes()
            ->with(['warehouseStocks.warehouse:id,name,type'])
            ->orderBy('id');

        if ($hotelOption) {
            $invQuery->where('hotel_id', $hotelOption);
        }
        if ($inventoryOption) {
            $invQuery->where('id', $inventoryOption);
        }

        if ($typeOption === 'ops') {
            $invQuery->whereIn('item_type', [Inventory::TYPE_OPS, Inventory::TYPE_OPS_GUDANG]);
        } elseif ($typeOption === 'produk') {
            $invQuery->where(function ($q) {
                $q->where('item_type', Inventory::TYPE_PRODUK)->orWhereNull('item_type');
            });
        } else {
            $invQuery->where(function ($q) {
                $q->whereIn('item_type', [Inventory::TYPE_PRODUK, Inventory::TYPE_OPS, Inventory::TYPE_OPS_GUDANG])
                    ->orWhereNull('item_type');
            });
        }

        $inventories = $invQuery->get();
        $rows = [];
        $itemsUpdated = 0;

        foreach ($inventories as $item) {
            $targetWh = $this->resolveTargetWarehouse((int) $item->hotel_id, Inventory::TYPE_OPS, $forcedWarehouse);
            if (!$targetWh) {
                $this->warn("Skip Inventory #{$item->id} ({$item->name}): tidak ada gudang untuk hotel #{$item->hotel_id}.");
                continue;
            }

            $beforeList = $item->warehouseStocks
                ->map(fn ($ws) => ($ws->warehouse->name ?? ('WH#' . $ws->warehouse_id)) . ':' . (int) $ws->stock)
                ->values()
                ->all();

            $currentTotal = (int) $item->warehouseStocks->sum('stock');
            $unallocated = max(0, (int) $item->stock) - $currentTotal;

            $staleZeroDisplayRows = $item->isOpsItem() && $targetWh->type !== 'display'
                ? $item->warehouseStocks->filter(fn ($ws) => (int) $ws->stock === 0 && ($ws->warehouse?->type ?? '') === 'display')
                : collect();

            $opsDisplayRowsToMove = ($moveOpsEtalase && $item->isOpsItem() && $targetWh->type !== 'display')
                ? $item->warehouseStocks->filter(fn ($ws) => (int) $ws->stock > 0 && ($ws->warehouse?->type ?? '') === 'display')
                : collect();

            $movedFromEtalase = (int) $opsDisplayRowsToMove->sum('stock');
            $needsInitialRow = $item->isOpsItem() && $item->warehouseStocks->isEmpty();

            if ($unallocated <= 0 && $staleZeroDisplayRows->isEmpty() && $movedFromEtalase <= 0 && !$needsInitialRow) {
                continue;
            }

            $addToTarget = max(0, $unallocated) + $movedFromEtalase;

            if (!$dryRun) {
                DB::transaction(function () use ($item, $targetWh, $addToTarget, $staleZeroDisplayRows, $opsDisplayRowsToMove, $needsInitialRow) {
                    if ($addToTarget > 0 || $needsInitialRow) {
                        $stockRow = InventoryWarehouseStock::firstOrCreate(
                            ['inventory_id' => $item->id, 'warehouse_id' => $targetWh->id],
                            ['stock' => 0]
                        );
                        if ($addToTarget > 0) {
                            $stockRow->increment('stock', $addToTarget);
                        }
                    }

                    if ($staleZeroDisplayRows->isNotEmpty()) {
                        InventoryWarehouseStock::whereIn('id', $staleZeroDisplayRows->pluck('id'))->delete();
                    }

                    if ($opsDisplayRowsToMove->isNotEmpty()) {
                        InventoryWarehouseStock::whereIn('id', $opsDisplayRowsToMove->pluck('id'))->delete();
                    }
                });

                $item->load(['warehouseStocks.warehouse:id,name,type']);
                $afterList = $item->warehouseStocks
                    ->map(fn ($ws) => ($ws->warehouse->name ?? ('WH#' . $ws->warehouse_id)) . ':' . (int) $ws->stock)
                    ->values()
                    ->all();
            } else {
                $simulated = [];
                foreach ($item->warehouseStocks as $ws) {
                    if ($staleZeroDisplayRows->contains('id', $ws->id) || $opsDisplayRowsToMove->contains('id', $ws->id)) {
                        continue;
                    }
                    $whKey = $ws->warehouse->name ?? ('WH#' . $ws->warehouse_id);
                    $simulated[$whKey] = ($simulated[$whKey] ?? 0) + (int) $ws->stock;
                }
                if ($addToTarget > 0 || $needsInitialRow) {
                    $simulated[$targetWh->name] = ($simulated[$targetWh->name] ?? 0) + $addToTarget;
                }
                $afterList = [];
                foreach ($simulated as $name => $qty) {
                    $afterList[] = "{$name}:{$qty}";
                }
            }

            $rows[] = [
                $item->id,
                $item->hotel_id,
                $item->name,
                $item->item_type ?? 'produk',
                $item->stock,
                empty($beforeList) ? '-' : implode(', ', $beforeList),
                empty($afterList) ? '-' : implode(', ', $afterList),
            ];
            $itemsUpdated++;
        }

        if (!empty($rows)) {
            $this->table(['ID', 'Hotel', 'Nama Barang', 'Tipe', 'Stock', 'Sebelum', 'Sesudah'], $rows);
        }

        $prefix = $dryRun ? '[DRY RUN] ' : '';
        $this->info("{$prefix}Selesai. {$purchasesUpdated} Purchase Order dan {$itemsUpdated} item inventory disinkronkan.");

        return Command::SUCCESS;
    }

    protected function resolveTargetWarehouse(int $hotelId, string $itemType, ?Warehouse $forcedWarehouse): ?Warehouse
    {
        if ($forcedWarehouse) {
            if ((int) $forcedWarehouse->hotel_id === $hotelId) {
                return $forcedWarehouse;
            }
            $this->warn("Warehouse #{$forcedWarehouse->id} milik hotel #{$forcedWarehouse->hotel_id}, tidak cocok untuk hotel #{$hotelId}; fallback ke gudang default hotel #{$hotelId}.");
        }

        return Inventory::resolveDefaultWarehouse($hotelId, $itemType);
    }
}
