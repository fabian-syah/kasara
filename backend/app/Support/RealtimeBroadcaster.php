<?php

namespace App\Support;

use App\Events\DomainDataChanged;
use App\Events\InventoryLogEvent;
use App\Events\StockInEvent;
use App\Events\StockOutEvent;
use App\Models\Inventory;
use App\Models\InventoryLog;
use App\Models\ProductDetail;
use App\Models\StockOut;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RealtimeBroadcaster
{
    /**
     * Extract normalized location descriptors from any model or payload.
     *
     * @return array<int, array{type: string, id: int}>
     */
    public static function extractLocations($model): array
    {
        if (!$model) {
            return [];
        }

        $locations = [];
        $seen = [];

        $add = static function (?string $type, $id) use (&$locations, &$seen): void {
            if (!$type || !$id) {
                return;
            }
            $normalizedType = match (strtolower((string) $type)) {
                'branch', 'app\\models\\branch' => 'branch',
                'online_shop', 'onlineshop', 'app\\models\\onlineshop' => 'online_shop',
                'warehouse', 'app\\models\\warehouse' => 'warehouse',
                'distributor', 'app\\models\\distributor' => 'distributor',
                default => null,
            };
            if (!$normalizedType) {
                return;
            }
            $intId = (int) $id;
            if ($intId <= 0) {
                return;
            }
            $key = "{$normalizedType}:{$intId}";
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $locations[] = ['type' => $normalizedType, 'id' => $intId];
            }
        };

        $add(data_get($model, 'placement_type'), data_get($model, 'placement_id'));
        $add('branch', data_get($model, 'branch_id'));
        $add('online_shop', data_get($model, 'online_shop_id'));
        $add('warehouse', data_get($model, 'warehouse_id'));
        $add('distributor', data_get($model, 'distributor_id'));
        $add(data_get($model, 'destination_type'), data_get($model, 'destination_id'));
        $add('branch', data_get($model, 'destination_branch_id'));
        $add('warehouse', data_get($model, 'return_destination_id'));

        if (empty($locations) && is_object($model) && method_exists($model, 'user') && $model->user) {
            $add('branch', $model->user->branch_id);
            $add('online_shop', $model->user->online_shop_id);
            $add('warehouse', $model->user->warehouse_id);
            $add('distributor', $model->user->distributor_id);
        }

        return $locations;
    }

    /**
     * Build PrivateChannel list for scoped location broadcasting + global admin channel.
     *
     * @return array<int, PrivateChannel>
     */
    public static function channelsForModel($model): array
    {
        $channels = [new PrivateChannel('global.realtime')];
        $seen = ['global.realtime' => true];

        foreach (self::extractLocations($model) as $loc) {
            $name = "location.{$loc['type']}.{$loc['id']}";
            if (!isset($seen[$name])) {
                $seen[$name] = true;
                $channels[] = new PrivateChannel($name);
            }
        }

        return $channels;
    }

    /**
     * Run callback safely after any active DB transaction commits.
     */
    public static function afterCommit(callable $callback): void
    {
        $runner = static function () use ($callback): void {
            try {
                $callback();
            } catch (\Throwable $e) {
                Log::warning('Realtime broadcast failed: ' . $e->getMessage());
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($runner);
        } else {
            $runner();
        }
    }

    public static function emit(
        string $domain,
        string $action = 'updated',
        array $locations = [],
        array $meta = [],
        bool $toOthers = false
    ): void {
        self::afterCommit(static function () use ($domain, $action, $locations, $meta, $toOthers): void {
            $event = new DomainDataChanged($domain, $action, $locations, $meta);
            if ($toOthers) {
                broadcast($event)->toOthers();
            } else {
                broadcast($event);
            }
        });
    }

    public static function emitStockIn($item, ?InventoryLog $log = null, string $action = 'created'): void
    {
        $itemId = is_object($item) ? $item->id : null;
        $isProductDetail = $item instanceof ProductDetail;
        $isInventory = $item instanceof Inventory;
        $logId = $log?->id;

        self::afterCommit(static function () use ($item, $log, $itemId, $isProductDetail, $isInventory, $logId, $action): void {
            $freshItem = $item;
            if ($itemId && $isProductDetail && (!$item->relationLoaded('product') || !$item->relationLoaded('placement'))) {
                $freshItem = ProductDetail::with(['product', 'distributor', 'user', 'placement'])->find($itemId) ?? $item;
            } elseif ($itemId && $isInventory && (!$item->relationLoaded('product') || !$item->relationLoaded('placement'))) {
                $freshItem = Inventory::with(['product', 'user', 'distributor', 'placement'])->find($itemId) ?? $item;
            }

            broadcast(new StockInEvent($freshItem));

            if ($logId) {
                $freshLog = ($log && $log->relationLoaded('product') && $log->relationLoaded('user'))
                    ? $log
                    : InventoryLog::with(['product', 'user', 'distributor', 'branch', 'warehouse', 'onlineShop'])->find($logId);
                if ($freshLog) {
                    broadcast(new InventoryLogEvent($freshLog));
                }
            }

            $locations = self::extractLocations($freshItem);
            broadcast(new DomainDataChanged('inventory', $action, $locations, [
                'id' => $itemId,
                'type' => $isProductDetail ? 'hp' : 'non-hp',
            ]));
        });
    }

    /**
     * Batch-load relations once and broadcast StockInEvent + InventoryLogEvent without N+1 queries.
     */
    public static function emitStockInBatch(array $items, array $logsByItemId = [], string $action = 'created'): void
    {
        if (empty($items)) {
            return;
        }

        self::afterCommit(static function () use ($items, $logsByItemId, $action): void {
            $collection = new \Illuminate\Database\Eloquent\Collection($items);
            $first = $collection->first();
            if ($first instanceof ProductDetail) {
                $collection->loadMissing(['product', 'distributor', 'user', 'placement']);
            } elseif ($first instanceof Inventory) {
                $collection->loadMissing(['product', 'user', 'distributor', 'placement']);
            }

            if (!empty($logsByItemId)) {
                $logCol = new \Illuminate\Database\Eloquent\Collection(array_values($logsByItemId));
                $logCol->loadMissing(['product', 'user', 'distributor', 'branch', 'warehouse', 'onlineShop']);
            }

            $locationsSeen = [];
            $batchedLocations = [];

            foreach ($collection as $freshItem) {
                broadcast(new StockInEvent($freshItem));

                $log = $logsByItemId[$freshItem->id] ?? null;
                if ($log) {
                    broadcast(new InventoryLogEvent($log));
                }

                foreach (self::extractLocations($freshItem) as $loc) {
                    $key = "{$loc['type']}:{$loc['id']}";
                    if (!isset($locationsSeen[$key])) {
                        $locationsSeen[$key] = true;
                        $batchedLocations[] = $loc;
                    }
                }
            }

            broadcast(new DomainDataChanged('inventory', $action, $batchedLocations, [
                'count' => $collection->count(),
                'type' => ($first instanceof ProductDetail) ? 'hp' : 'non-hp',
            ]));
        });
    }

    public static function emitStockOut(StockOut $stockOut, string $action = 'created', bool $toOthers = true): void
    {
        $stockOutId = $stockOut->id;

        self::afterCommit(static function () use ($stockOutId, $action, $toOthers): void {
            $fresh = StockOut::with([
                'items.product',
                'items.distributor',
                'nonHpItems.product',
                'nonHpDetails.product',
                'nonHpDetails.distributor',
                'user.branch',
                'user.onlineShop',
                'user.warehouse',
                'branch',
                'onlineShop',
                'warehouse',
                'paymentMethod',
            ])->find($stockOutId);

            if (!$fresh) {
                return;
            }

            $event = new StockOutEvent($fresh);
            if ($toOthers) {
                broadcast($event)->toOthers();
            } else {
                broadcast($event);
            }

            $locations = self::extractLocations($fresh);
            $cat = strtolower((string) $fresh->category);
            $domain = match (true) {
                $cat === 'pindah_cabang' => 'transfers',
                in_array($cat, ['barang_masuk', 'retur', 'retur_suplier', 'kesalahan_input', 'unit_rusak', 'hilang', 'out', 'keluar'], true) => 'inventory',
                default => 'sales',
            };

            if ($domain !== 'inventory') {
                broadcast(new DomainDataChanged($domain, $action, $locations, [
                    'id' => $fresh->id,
                    'receipt_id' => $fresh->receipt_id,
                    'category' => $fresh->category,
                    'status' => $fresh->status,
                ]));
            }

            // Sales, transfers, and returns also mutate inventory
            broadcast(new DomainDataChanged('inventory', $action, $locations, [
                'stock_out_id' => $fresh->id,
                'category' => $fresh->category,
            ]));

            if (in_array($fresh->category, ['penjualan_store', 'penjualan_offline', 'penjualan_online_toko', 'shopee', 'orderan_online', 'tukar_tambah', 'tukar_unit', 'downgrade', 'dp', 'pelunasan_dp', 'cancel_penjualan', 'refund', 'refund_dp'], true)) {
                broadcast(new DomainDataChanged('ranking', $action, $locations, [
                    'stock_out_id' => $fresh->id,
                ]));
            }
        });
    }
}
