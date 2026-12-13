<?php

namespace App\Http\Controllers;

use App\Models\StockOut;
use App\Models\Product;
use App\Models\ProductDetail;
use App\Models\User;
use App\Models\AuditAnswer;
use App\Models\AuditProfit;
use App\Models\Question;
use App\Models\Branch;
use App\Models\OnlineShop;
use App\Models\Warehouse;
use App\Models\Distributor;
use App\Models\Inventory;
use App\Models\PaymentMethod;
use App\Models\ProductPrice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Octane\Facades\Octane;

class AuditController extends Controller
{
    private static function fetchExchangeMaps(iterable $rows): array
    {
        $ttReceipts = [];
        $dgReceipts = [];

        foreach ($rows as $row) {
            $cleanReceipt = strtolower(trim((string) ($row->receipt_id ?? '')));
            if ($cleanReceipt === '') {
                continue;
            }
            $cat = strtolower(str_replace(' ', '_', (string) ($row->category ?? '')));
            $notes = strtolower((string) ($row->notes ?? ''));
            $sa = strtolower((string) ($row->sales_account ?? ''));

            if ($cat === 'tukar_tambah' || str_contains($notes, 'tukar tambah') || str_contains($notes, 'tukar_tambah') || str_contains($sa, 'tukar tambah') || str_contains($sa, 'tukar_tambah')) {
                $ttReceipts[$cleanReceipt] = $cleanReceipt;
            }
            if ($cat === 'downgrade' || str_contains($notes, 'downgrade') || str_contains($sa, 'downgrade')) {
                $dgReceipts[$cleanReceipt] = $cleanReceipt;
            }
        }

        $ttMap = [];
        if (!empty($ttReceipts)) {
            foreach (array_chunk(array_values($ttReceipts), 500) as $chunk) {
                $records = DB::table('tukar_tambahs')
                    ->whereIn(DB::raw('LOWER(TRIM(receipt_id))'), $chunk)
                    ->select(
                        DB::raw('LOWER(TRIM(receipt_id)) as clean_receipt_id'),
                        DB::raw('COALESCE(SUM(outgoing_price), 0) as outgoing_price'),
                        DB::raw('COALESCE(SUM(incoming_cost_price), 0) as incoming_cost_price')
                    )
                    ->groupBy(DB::raw('LOWER(TRIM(receipt_id))'))
                    ->get();
                foreach ($records as $rec) {
                    $ttMap[$rec->clean_receipt_id] = $rec;
                }
            }
        }

        $dgMap = [];
        if (!empty($dgReceipts)) {
            foreach (array_chunk(array_values($dgReceipts), 500) as $chunk) {
                $records = DB::table('downgrades')
                    ->whereIn(DB::raw('LOWER(TRIM(receipt_id))'), $chunk)
                    ->select(
                        DB::raw('LOWER(TRIM(receipt_id)) as clean_receipt_id'),
                        DB::raw('COALESCE(SUM(outgoing_price), 0) as outgoing_price'),
                        DB::raw('COALESCE(SUM(incoming_cost_price), 0) as incoming_cost_price')
                    )
                    ->groupBy(DB::raw('LOWER(TRIM(receipt_id))'))
                    ->get();
                foreach ($records as $rec) {
                    $dgMap[$rec->clean_receipt_id] = $rec;
                }
            }
        }

        return ['tt' => $ttMap, 'dg' => $dgMap];
    }

    /**
     * Get aggregated sales data for audit dashboard/reports.
     * Scoped to branches accessible by the user.
     */
    public function sales(Request $request)
    {
        $__perfStart = microtime(true);
        try {
            $user = $request->user();
            $branchIds = $user->getAccessibleBranchIds();
            if ($user->hasRole('leader') && empty($branchIds) && $user->branch_id) {
                $branchIds = [$user->branch_id];
            }
            $onlineShopIds = $user->getAccessibleOnlineShopIds();
            $warehouseIds = $user->getAccessibleWarehouseIds();
            $distributorIds = $user->getAccessibleDistributorIds();

            // Global exclusion for super_admin, analist, and audit roles
            if ($user->hasAnyRole(['super_admin', 'analist', 'analis', 'audit'])) {
                $excludedTerms = config('kasara.excluded_keywords') ?: [];

                if (!empty($branchIds)) {
                    $branchIds = Branch::whereIn('id', $branchIds)
                        ->when(!empty($excludedTerms), function ($q) use ($excludedTerms) {
                            $q->where(function ($sq) use ($excludedTerms) {
                                foreach ($excludedTerms as $term) {
                                    $sq->where('name', 'not ilike', '%' . $term . '%');
                                }
                            });
                        })->pluck('id')->toArray();
                }

                if (!empty($onlineShopIds)) {
                    $onlineShopIds = OnlineShop::whereIn('id', $onlineShopIds)
                        ->when(!empty($excludedTerms), function ($q) use ($excludedTerms) {
                            $q->where(function ($sq) use ($excludedTerms) {
                                foreach ($excludedTerms as $term) {
                                    $sq->where('name', 'not ilike', '%' . $term . '%');
                                }
                            });
                        })->pluck('id')->toArray();
                }

                if (!empty($warehouseIds)) {
                    $warehouseIds = Warehouse::whereIn('id', $warehouseIds)
                        ->when(!empty($excludedTerms), function ($q) use ($excludedTerms) {
                            $q->where(function ($sq) use ($excludedTerms) {
                                foreach ($excludedTerms as $term) {
                                    $sq->where('name', 'not ilike', '%' . $term . '%');
                                }
                            });
                        })->pluck('id')->toArray();
                }
            }

            if (empty($branchIds) && empty($onlineShopIds) && empty($warehouseIds) && empty($distributorIds)) {
                return response()->json([
                    'audit_stats' => [
                        'sudah_diaudit' => 0,
                        'belum_diaudit' => 0,
                        'total_cancel' => 0,
                        'total_transaksi' => 0
                    ],
                    'data' => ['data' => []],
                    'brand_sales' => [],
                    'cs_sales' => [],
                    'report_summary' => null
                ]);
            }

            if ($request->query('period') === 'all' || $request->query('start_date') === 'all' || ($request->has('start_date') && empty($request->start_date) && $request->has('end_date') && empty($request->end_date))) {
                $startDate = '2000-01-01';
                $endDate = now()->toDateString();
            } else {
                $startDate = $request->filled('start_date') ? $request->start_date : now()->startOfMonth()->toDateString();
                $endDate = $request->filled('end_date') ? $request->end_date : now()->toDateString();
            }

            // No more clipping logic here to prevent data loss on monthly reports.
            // Frontend will handle valid date ranges.

            $requestedBranchId = $request->branch_id;
            $requestedOnlineShopId = $request->online_shop_id;
            $requestedDistributorId = $request->distributor_id;
            $requestedWarehouseId = $request->warehouse_id;
            $requestedLocationType = $request->location_type; // Capture location type (branch/online)

            // Stock all-time logic
            $stockStartDate = '2000-01-01';
            $stockEndDate = now()->toDateString();

            $isUnrestricted = $user->hasAnyRole(['super_admin', 'owner', 'pimpinan', 'management', 'admin', 'analist', 'analis', 'leader', 'developer', 'pimpinan_pusat', 'audit']);
            $isAnalist = $user->hasAnyRole(['analist', 'analis', 'audit']);
            $isSuperAdmin = $user->hasAnyRole(['super_admin', 'audit']);
            $currentRoles = $user->roles()->pluck('name')->toArray();
            $isInventoryRole = $user->hasRole('inventory');
            $userId = $user->id;
            $userName = $user->name;

            // Fallback: If ID is not numeric, it might be a name
            if ($requestedBranchId && !is_numeric($requestedBranchId)) {
                $foundBranch = Branch::where('name', 'ilike', '%' . $requestedBranchId . '%')->first();
                $requestedBranchId = $foundBranch ? $foundBranch->id : null;
            }
            if ($requestedOnlineShopId && !is_numeric($requestedOnlineShopId)) {
                $foundOs = OnlineShop::where('name', 'ilike', '%' . $requestedOnlineShopId . '%')->first();
                $requestedOnlineShopId = $foundOs ? $foundOs->id : null;
            }
            if ($requestedWarehouseId && !is_numeric($requestedWarehouseId)) {
                $foundWarehouse = Warehouse::where('name', 'ilike', '%' . $requestedWarehouseId . '%')->first();
                $requestedWarehouseId = $foundWarehouse ? $foundWarehouse->id : null;
            }
            if ($requestedDistributorId && !is_numeric($requestedDistributorId)) {
                $foundDistributor = Distributor::where('name', 'ilike', '%' . $requestedDistributorId . '%')->first();
                $requestedDistributorId = $foundDistributor ? $foundDistributor->id : null;
            }

            $requestedCategory = $request->category;
            $requestedSearch = $request->search;
            $requestedCondition = $request->condition;
            $requestedProductTypeId = $request->product_type_id;
            $requestedCapacity = $request->capacity;

            // Leader scoping: ensure leader is locked to their accessible branch(es)
            if ($user->hasRole('leader')) {
                if (empty($branchIds) && $user->branch_id) {
                    $branchIds = [$user->branch_id];
                }
                if ($requestedBranchId && !in_array((int)$requestedBranchId, array_map('intval', $branchIds))) {
                    $requestedBranchId = !empty($branchIds) ? $branchIds[0] : null;
                }
                if (!$requestedBranchId && !empty($branchIds)) {
                    $requestedBranchId = $branchIds[0];
                }
                $requestedLocationType = 'branch';
                $onlineShopIds = [];
                $warehouseIds = [];
                $distributorIds = [];
            }

            // Apply global partitioning based on location type
            if ($requestedLocationType === 'branch') {
                $onlineShopIds = [];
                $warehouseIds = [];
                $distributorIds = [];
            } elseif ($requestedLocationType === 'online') {
                $branchIds = [];
                $warehouseIds = [];
                $distributorIds = [];
            }

            $scopeToAccess = function ($query) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $isInventoryRole, $userId) {
                if ($isInventoryRole) {
                    $query->where(function ($q) use ($userId) {
                        $q->where('stock_outs.user_id', $userId)
                            ->orWhere('stock_outs.inventory_user_id', $userId);
                    });
                    return;
                }
                $query->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                    if ($requestedBranchId) {
                        $q->where(function ($sq) use ($requestedBranchId) {
                            $sq->where('stock_outs.branch_id', $requestedBranchId)
                                ->orWhereHas('user', fn($uq) => $uq->where('branch_id', $requestedBranchId));
                        });
                    } elseif ($requestedOnlineShopId) {
                        $q->where(function ($sq) use ($requestedOnlineShopId) {
                            $sq->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                                ->orWhereHas('user', fn($uq) => $uq->where('online_shop_id', $requestedOnlineShopId));
                        });
                    } elseif ($requestedWarehouseId) {
                        $q->where('stock_outs.warehouse_id', $requestedWarehouseId);
                    } elseif ($requestedDistributorId) {
                        $q->whereHas('user', fn($uq) => $uq->where('distributor_id', $requestedDistributorId));
                    } else {
                        $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                            if (!empty($branchIds)) {
                                $sub->orWhereIn('stock_outs.branch_id', $branchIds)
                                    ->orWhereHas('user', fn($uq) => $uq->whereIn('branch_id', $branchIds));
                            }
                            if (!empty($onlineShopIds)) {
                                $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds)
                                    ->orWhereHas('user', fn($uq) => $uq->whereIn('online_shop_id', $onlineShopIds));
                            }
                            if (!empty($warehouseIds)) {
                                $sub->orWhereIn('stock_outs.warehouse_id', $warehouseIds)
                                    ->orWhereHas('user', fn($uq) => $uq->whereIn('warehouse_id', $warehouseIds));
                            }
                            if (!empty($distributorIds)) {
                                $sub->orWhereHas('user', fn($uq) => $uq->whereIn('distributor_id', $distributorIds));
                            }
                        });
                    }
                });
            };

            // Scoper for DB::table queries that have 'users' join already
            $dbScope = function ($query) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $isInventoryRole, $userId) {
                if ($isInventoryRole) {
                    $query->where(function ($q) use ($userId) {
                        $q->where('stock_outs.user_id', $userId)
                            ->orWhere('stock_outs.inventory_user_id', $userId);
                    });
                    return;
                }
                $query->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                    if ($requestedBranchId) {
                        $sub->where('users.branch_id', $requestedBranchId);
                    } elseif ($requestedOnlineShopId) {
                        $sub->where('users.online_shop_id', $requestedOnlineShopId);
                    } elseif ($requestedWarehouseId) {
                        $sub->where('users.warehouse_id', $requestedWarehouseId);
                    } elseif ($requestedDistributorId) {
                        $sub->where('users.distributor_id', $requestedDistributorId);
                    } else {
                        $sub->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                            if (!empty($branchIds))
                                $q->orWhereIn('users.branch_id', $branchIds);
                            if (!empty($onlineShopIds))
                                $q->orWhereIn('users.online_shop_id', $onlineShopIds);
                            if (!empty($warehouseIds))
                                $q->orWhereIn('users.warehouse_id', $warehouseIds);
                            if (!empty($distributorIds))
                                $q->orWhereIn('users.distributor_id', $distributorIds);
                        });
                    }
                });
            };

            $successCategories = ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'tukar_unit', 'tukar_tambah', 'downgrade', 'sale', 'pos', 'SALE', 'POS', 'Sale', 'Pos', 'PENJUALAN_STORE', 'Penjualan_Store', 'bundling', 'brand_ambassador', 'event_/_sponsorship', 'event_sponsorship', 'dp', 'pelunasan_dp'];
            $activityCategories = ['refund', 'refund_dp', 'angkat_barang', 'cancel_penjualan', 'balancing'];
            $salesCategories = array_merge($successCategories, $activityCategories);

            // Optimization: Pre-fetch meta data to avoid N+1 in loops
            $isLite = $request->boolean('lite');
            $branches = Branch::all()->keyBy('id');
            $onlineShops = OnlineShop::all()->keyBy('id');
            $warehouses = Warehouse::all()->keyBy('id');
            $questions = $isLite ? collect() : Question::all()->groupBy('category');
            $paymentMethods = PaymentMethod::all()->keyBy('id');
            $distributors = Distributor::all()->keyBy('id');
            $productTypes = \App\Models\ProductType::with('brand')->get()->keyBy('id');

            // Define a manual helper because closures inside Octane can be tricky
            $helper_scopeUser = function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $isInventoryRole, $userId) {
                if ($isInventoryRole) {
                    $q->where(function ($sq) use ($userId) {
                        $sq->where('users.id', $userId); // helper_scopeUser applies to users table
                    });
                    return;
                }
                $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                    if ($requestedBranchId) {
                        $sub->where('users.branch_id', $requestedBranchId);
                    } elseif ($requestedOnlineShopId) {
                        $sub->where('users.online_shop_id', $requestedOnlineShopId);
                    } elseif ($requestedWarehouseId) {
                        $sub->where('users.warehouse_id', $requestedWarehouseId);
                    } elseif ($requestedDistributorId) {
                        $sub->where('users.distributor_id', $requestedDistributorId);
                    } else {
                        if (!empty($branchIds))
                            $sub->orWhereIn('users.branch_id', $branchIds);
                        if (!empty($onlineShopIds))
                            $sub->orWhereIn('users.online_shop_id', $onlineShopIds);
                        if (!empty($warehouseIds))
                            $sub->orWhereIn('users.warehouse_id', $warehouseIds);
                        if (!empty($distributorIds))
                            $sub->orWhereIn('users.distributor_id', $distributorIds);

                        // If restricted but no access
                        if (empty($branchIds) && empty($onlineShopIds) && empty($warehouseIds) && empty($distributorIds)) {
                            $sub->whereRaw('1=0');
                        }
                    }
                });
            };

            // Normalize categories before parallel execution
            $normalizedSalesCategories = array_unique(array_map(function ($c) {
                return strtolower(str_replace(' ', '_', $c)); }, $salesCategories));
            $enableProfile = $request->boolean('__profile');

            // Use Octane to run independent queries in parallel
            [$paginatedSales, $brandSalesRaw, $csSalesRaw, $dailyHistoryRaw, $typeStatsRaw, $conditionStatsRaw, $distributorStatsRaw, $soldProducts, $soldDistributors, $reportSummary] = Octane::concurrently([
                // 1. Paginated Sales Query
                function () use ($normalizedSalesCategories, $startDate, $endDate, $requestedCategory, $requestedSearch, $branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $isAnalist, $isInventoryRole, $userId, $userName) {

                    return StockOut::with(['items.product', 'nonHpDetails.product', 'user', 'inventoryUser', 'auditAnswers.auditor', 'cancelledByUser'])
                        ->whereIn(DB::raw("LOWER(REPLACE(category, ' ', '_'))"), $normalizedSalesCategories)
                        ->where(function ($q) use ($startDate, $endDate) {
                            $startTS = $startDate . ' 05:00:00';
                            $endTS = date('Y-m-d', strtotime($endDate . ' +1 day')) . ' 04:59:59';
                            $q->whereBetween('reporting_date', [$startDate, $endDate])
                                /* ->orWhereBetween('created_at', [$startTS, $endTS]) */ ;
                        })
                        ->when($requestedCategory && $requestedCategory !== 'all', function ($q) use ($requestedCategory) {
                            if ($requestedCategory === 'orderan_online' || $requestedCategory === 'shopee')
                                $q->whereIn('category', ['shopee', 'orderan_online']);
                            elseif ($requestedCategory === 'penjualan_store' || $requestedCategory === 'penjualan_offline')
                                $q->whereIn('category', ['penjualan_store', 'penjualan_offline']);
                            else
                                $q->where('category', $requestedCategory);
                        })
                        ->when($requestedSearch, function ($q) use ($requestedSearch) {
                            $s = $requestedSearch;
                            $q->where(function ($sq) use ($s) {
                                $sq->where('receipt_id', 'like', "%$s%")->orWhere('customer_name', 'like', "%$s%")->orWhere('receiver_name', 'like', "%$s%")->orWhere('shopee_receiver', 'like', "%$s%")->orWhereHas('user', fn($uq) => $uq->where('name', 'like', "%$s%"))->orWhereHas('items', fn($iq) => $iq->where('imei', 'like', "%$s%"))->orWhereHas('items.product', fn($pq) => $pq->where('name', 'like', "%$s%"))->orWhereHas('nonHpDetails.product', fn($pq) => $pq->where('name', 'like', "%$s%"));
                            });
                        })
                        ->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                            if ($requestedBranchId) {
                                $q->where(function ($sq) use ($requestedBranchId) {
                                    $sq->where('stock_outs.branch_id', $requestedBranchId)
                                        ->orWhereHas('user', fn($uq) => $uq->where('branch_id', $requestedBranchId));
                                });
                            } elseif ($requestedOnlineShopId) {
                                $q->where(function ($sq) use ($requestedOnlineShopId) {
                                    $sq->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                                        ->orWhereHas('user', fn($uq) => $uq->where('online_shop_id', $requestedOnlineShopId));
                                });
                            } elseif ($requestedWarehouseId) {
                                $q->where('stock_outs.warehouse_id', $requestedWarehouseId)
                                    ->orWhereHas('user', fn($uq) => $uq->where('warehouse_id', $requestedWarehouseId));
                            } elseif ($requestedDistributorId) {
                                $q->whereHas('user', fn($uq) => $uq->where('distributor_id', $requestedDistributorId));
                            } else {
                                $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                                    if (!empty($branchIds)) {
                                        $sub->orWhereIn('stock_outs.branch_id', $branchIds)
                                            ->orWhereHas('user', fn($uq) => $uq->whereIn('branch_id', $branchIds));
                                    }
                                    if (!empty($onlineShopIds)) {
                                        $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds)
                                            ->orWhereHas('user', fn($uq) => $uq->whereIn('online_shop_id', $onlineShopIds));
                                    }
                                    if (!empty($warehouseIds)) {
                                        $sub->orWhereIn('stock_outs.warehouse_id', $warehouseIds)
                                            ->orWhereHas('user', fn($uq) => $uq->whereIn('warehouse_id', $warehouseIds));
                                    }
                                    if (!empty($distributorIds)) {
                                        $sub->orWhereHas('user', fn($uq) => $uq->whereIn('distributor_id', $distributorIds));
                                    }
                                });
                            }
                        })
                        ->when($isInventoryRole, function ($q) use ($userId) {
                            $q->where(function ($sq) use ($userId) {
                                $sq->where('user_id', $userId)
                                    ->orWhere('inventory_user_id', $userId);
                            });
                        })
                        ->latest()->paginate(50);
                },

                // 2. Brand Stats
                function () use ($isLite, $successCategories, $startDate, $endDate, $branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $requestedCondition, $requestedProductTypeId, $requestedCapacity, $isAnalist) {
                    if ($isLite) return ['hp' => [], 'nhp' => []];
                    $startTS = $startDate . ' 05:00:00';
                    $endTS = date('Y-m-d', strtotime($endDate . ' +1 day')) . ' 04:59:59';

                    $hpQuery = DB::table('stock_out_items')->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')->join('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')->join('products', 'product_details.product_id', '=', 'products.id')->join('users', 'stock_outs.user_id', '=', 'users.id')->leftJoin('distributors', 'product_details.distributor_id', '=', 'distributors.id')->whereIn('stock_outs.category', $successCategories)
                        ->where(function ($q) use ($startDate, $endDate, $startTS, $endTS) {
                            $q->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                /* ->orWhereBetween('stock_outs.created_at', [$startTS, $endTS]) */ ;
                        })
                        ->when($requestedCondition, fn($q) => $q->where('product_details.condition', $requestedCondition))->when($requestedProductTypeId, fn($q) => $q->where('products.id', $requestedProductTypeId))->when($requestedCapacity, fn($q) => $q->where('product_details.storage', $requestedCapacity))->when($requestedDistributorId, fn($q) => $q->where('product_details.distributor_id', $requestedDistributorId))->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                            $userCheck = function ($sq, $col, $ids) {
                                $sq->orWhereIn("stock_outs.$col", $ids)
                                    ->orWhereExists(function ($sub) use ($col, $ids) {
                                        $sub->select(DB::raw(1))->from('users')
                                            ->whereRaw("users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id")
                                            ->whereIn("users.$col", $ids);
                                    });
                            };

                            if ($requestedBranchId) {
                                $q->where(function ($sq) use ($requestedBranchId) {
                                    $sq->where('stock_outs.branch_id', $requestedBranchId)
                                        ->orWhere('users.branch_id', $requestedBranchId);
                                });
                            } elseif ($requestedOnlineShopId) {
                                $q->where(function ($sq) use ($requestedOnlineShopId) {
                                    $sq->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                                        ->orWhere('users.online_shop_id', $requestedOnlineShopId);
                                });
                            } elseif ($requestedWarehouseId) {
                                $q->where(function ($sq) use ($requestedWarehouseId) {
                                    $sq->where('stock_outs.warehouse_id', $requestedWarehouseId)
                                        ->orWhere('users.warehouse_id', $requestedWarehouseId);
                                });
                            } elseif ($requestedDistributorId) {
                                $q->whereExists(fn($sub) => $sub->select(DB::raw(1))->from('users')->whereRaw("users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id")->where('users.distributor_id', $requestedDistributorId));
                            } else {
                                $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                                    if (!empty($branchIds))
                                        $sub->orWhereIn('stock_outs.branch_id', $branchIds);
                                    if (!empty($onlineShopIds))
                                        $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds);
                                    if (!empty($warehouseIds))
                                        $sub->orWhereIn('stock_outs.warehouse_id', $warehouseIds);
                                    if (!empty($distributorIds)) {
                                        $sub->orWhereExists(fn($ssq) => $ssq->select(DB::raw(1))->from('users')->whereRaw("users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id")->whereIn('users.distributor_id', $distributorIds));
                                    }
                                });
                            }
                        })->select('products.brand', 'products.name', 'product_details.condition', 'product_details.storage', 'distributors.name as distributor_name', DB::raw('count(*) as qty'))->groupBy('products.brand', 'products.name', 'product_details.condition', 'product_details.storage', 'distributors.name')->get();
                    $nhpQuery = DB::table('stock_out_non_hp_items')->join('stock_outs', 'stock_out_non_hp_items.stock_out_id', '=', 'stock_outs.id')->join('products', 'stock_out_non_hp_items.product_id', '=', 'products.id')->join('users', 'stock_outs.user_id', '=', 'users.id')->whereIn('stock_outs.category', $successCategories)
                        ->where(function ($q) use ($startDate, $endDate, $startTS, $endTS) {
                            $q->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                /* ->orWhereBetween('stock_outs.created_at', [$startTS, $endTS]) */ ;
                        })
                        ->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                            if ($requestedBranchId) {
                                $q->where(function ($sq) use ($requestedBranchId) {
                                    $sq->where('stock_outs.branch_id', $requestedBranchId)
                                        ->orWhere('users.branch_id', $requestedBranchId);
                                });
                            } elseif ($requestedOnlineShopId) {
                                $q->where(function ($sq) use ($requestedOnlineShopId) {
                                    $sq->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                                        ->orWhere('users.online_shop_id', $requestedOnlineShopId);
                                });
                            } elseif ($requestedWarehouseId) {
                                $q->where(function ($sq) use ($requestedWarehouseId) {
                                    $sq->where('stock_outs.warehouse_id', $requestedWarehouseId)
                                        ->orWhere('users.warehouse_id', $requestedWarehouseId);
                                });
                            } elseif ($requestedDistributorId) {
                                $q->whereExists(fn($sub) => $sub->select(DB::raw(1))->from('users')->whereRaw("users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id")->where('users.distributor_id', $requestedDistributorId));
                            } else {
                                $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                                    if (!empty($branchIds))
                                        $sub->orWhereIn('stock_outs.branch_id', $branchIds);
                                    if (!empty($onlineShopIds))
                                        $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds);
                                    if (!empty($warehouseIds))
                                        $sub->orWhereIn('stock_outs.warehouse_id', $warehouseIds);
                                });
                            }
                        })->select('products.brand', 'products.name', DB::raw('sum(quantity) as qty'))->groupBy('products.brand', 'products.name')->get();
                    return ['hp' => $hpQuery, 'nhp' => $nhpQuery];
                },

                // 3. CS Sales Stats
                function () use ($isLite, $salesCategories, $normalizedSalesCategories, $startDate, $endDate, $branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $isAnalist) {
                    if ($isLite) return [];
                    $baseQuery = DB::table('stock_outs')
                        ->leftJoin('users', 'stock_outs.user_id', '=', 'users.id')
                        ->whereNull('stock_outs.deleted_at');

                    // Unified date logic with created_at fallback
                    $startTS = $startDate . ' 05:00:00';
                    $endTS = date('Y-m-d', strtotime($endDate . ' +1 day')) . ' 04:59:59';

                    $applyLocationScope = function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                        if ($requestedBranchId) {
                            $q->where(function ($sq) use ($requestedBranchId) {
                                $sq->where('stock_outs.branch_id', $requestedBranchId)
                                    ->orWhere(fn($fb) => $fb->whereNull('stock_outs.branch_id')->where('users.branch_id', $requestedBranchId));
                            });
                        } elseif ($requestedOnlineShopId) {
                            $q->where(function ($sq) use ($requestedOnlineShopId) {
                                $sq->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                                    ->orWhere(fn($fb) => $fb->whereNull('stock_outs.online_shop_id')->where('users.online_shop_id', $requestedOnlineShopId));
                            });
                        } elseif ($requestedWarehouseId) {
                            $q->where(function ($sq) use ($requestedWarehouseId) {
                                $sq->where('stock_outs.warehouse_id', $requestedWarehouseId)
                                    ->orWhere(fn($fb) => $fb->whereNull('stock_outs.warehouse_id')->where('users.warehouse_id', $requestedWarehouseId));
                            });
                        } elseif ($requestedDistributorId) {
                            $q->whereExists(fn($sub) => $sub->select(DB::raw(1))->from('users')->whereRaw("users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id")->where('users.distributor_id', $requestedDistributorId));
                        } else {
                            $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                                if (!empty($branchIds))
                                    $sub->orWhereIn('stock_outs.branch_id', $branchIds);
                                if (!empty($onlineShopIds))
                                    $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds);
                                if (!empty($warehouseIds))
                                    $sub->orWhereIn('stock_outs.warehouse_id', $warehouseIds);
                                if (!empty($distributorIds)) {
                                    $sub->orWhereExists(fn($ssq) => $ssq->select(DB::raw(1))->from('users')->whereRaw("users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id")->whereIn('users.distributor_id', $distributorIds));
                                }
                            });
                        }
                    };

                    // AUTO-REPAIR: Scoped to the active slice so monthly/filtered views don't scan/lock all branches
                    $unmappedQuery = DB::table('stock_outs')
                        ->leftJoin('users', 'stock_outs.user_id', '=', 'users.id')
                        ->whereNull('stock_outs.deleted_at')
                        ->whereIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), $normalizedSalesCategories)
                        ->where(function ($q) {
                            $q->whereNull('stock_outs.inventory_user_id')
                                ->orWhereRaw('stock_outs.inventory_user_id = stock_outs.user_id');
                        })
                        ->whereNotNull('stock_outs.sales_account')
                        ->whereBetween('stock_outs.reporting_date', [$startDate, $endDate]);
                    $applyLocationScope($unmappedQuery);

                    $unmappedNames = $unmappedQuery->distinct()->pluck('stock_outs.sales_account');

                    if ($unmappedNames->isNotEmpty()) {
                        $allUsers = \App\Models\User::select(['id', 'name', 'full_name'])->orderBy('id')->get();
                        $usersMap = [];
                        foreach ($unmappedNames as $typedName) {
                            $cleanTyped = strtolower(trim($typedName));
                            if (!$cleanTyped)
                                continue;

                            $matchedUser = $allUsers->first(function ($u) use ($cleanTyped) {
                                return strtolower(trim($u->name ?? '')) === $cleanTyped
                                    || strtolower(trim($u->full_name ?? '')) === $cleanTyped;
                            });

                            if ($matchedUser) {
                                $usersMap[$typedName] = $matchedUser->id;
                            }
                        }

                        foreach ($usersMap as $name => $userId) {
                            $updateQuery = DB::table('stock_outs')
                                ->whereNull('deleted_at')
                                ->whereIn(DB::raw("LOWER(REPLACE(category, ' ', '_'))"), $normalizedSalesCategories)
                                ->where(function ($q) {
                                    $q->whereNull('inventory_user_id')
                                        ->orWhereRaw('inventory_user_id = user_id');
                                })
                                ->where('sales_account', $name)
                                ->whereBetween('reporting_date', [$startDate, $endDate])
                                ->where(function ($q) use ($userId) {
                                    $q->whereNull('inventory_user_id')->orWhere('inventory_user_id', '!=', $userId);
                                });
                            if ($requestedBranchId) {
                                $updateQuery->where('branch_id', $requestedBranchId);
                            } elseif ($requestedOnlineShopId) {
                                $updateQuery->where('online_shop_id', $requestedOnlineShopId);
                            } elseif ($requestedWarehouseId) {
                                $updateQuery->where('warehouse_id', $requestedWarehouseId);
                            }
                            $updateQuery->update(['inventory_user_id' => $userId]);
                        }
                    }

                    $baseQuery->where(function ($q) use ($startDate, $endDate, $startTS, $endTS) {
                        $q->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                            /* ->orWhereBetween('stock_outs.created_at', [$startTS, $endTS]) */ ;
                    });

                    $baseQuery->where(function ($q) use ($applyLocationScope) {
                        $applyLocationScope($q);
                    });

                    // Breakdown Query - Include All (Sales & Activity)
                    $breakdownBase = (clone $baseQuery);

                    $hpBreakdown = (clone $breakdownBase)->join('stock_out_items', 'stock_outs.id', '=', 'stock_out_items.stock_out_id')
                        ->join('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')
                        ->join('products', 'product_details.product_id', '=', 'products.id')
                        ->leftJoin('distributors', 'product_details.distributor_id', '=', 'distributors.id')
                        ->select(
                            DB::raw('COALESCE(stock_outs.inventory_user_id, stock_outs.user_id) as owner_id'),
                            'products.brand',
                            'products.name',
                            'product_details.condition',
                            'product_details.storage',
                            'distributors.name as distributor',
                            'stock_outs.category',
                            DB::raw('count(*) as qty')
                        )
                        ->groupBy('owner_id', 'products.brand', 'products.name', 'product_details.condition', 'product_details.storage', 'distributors.name', 'stock_outs.category')
                        ->get()->groupBy('owner_id');

                    $nhpBreakdown = (clone $breakdownBase)->join('stock_out_non_hp_items', 'stock_outs.id', '=', 'stock_out_non_hp_items.stock_out_id')
                        ->join('products', 'stock_out_non_hp_items.product_id', '=', 'products.id')
                        ->leftJoin('distributors', 'stock_out_non_hp_items.distributor_id', '=', 'distributors.id')
                        ->select(
                            DB::raw('COALESCE(stock_outs.inventory_user_id, stock_outs.user_id) as owner_id'),
                            'products.brand',
                            'products.name',
                            'distributors.name as distributor',
                            'stock_outs.category',
                            DB::raw('sum(stock_out_non_hp_items.quantity) as qty')
                        )
                        ->groupBy('owner_id', 'products.brand', 'products.name', 'distributors.name', 'stock_outs.category')
                        ->get()->groupBy('owner_id');

                    // Define specific categories
                    $stdSalesCats = ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'sale', 'pos', 'SALE', 'POS', 'Sale', 'Pos', 'PENJUALAN_STORE', 'Penjualan_Store', 'bundling', 'balancing'];
                    $normalizedStdSalesCats = array_unique(array_map(fn($c) => strtolower(str_replace(' ', '_', $c)), $stdSalesCats));
                    $activityCats = ['tukar_unit', 'tukar_tambah', 'downgrade', 'angkat_barang', 'refund', 'retur'];

                    // Sales Stats Query (Only standard sales)
                    $salesBase = (clone $baseQuery)->where(function ($q) use ($normalizedStdSalesCats) {
                        $q->whereIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), $normalizedStdSalesCats)
                            ->orWhereNull('stock_outs.category');
                    });

                    $itemStatsQuery = (clone $salesBase)->leftJoin('stock_out_items', 'stock_outs.id', '=', 'stock_out_items.stock_out_id')->leftJoin('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')->leftJoin('products', 'product_details.product_id', '=', 'products.id')->select(DB::raw('COALESCE(stock_outs.inventory_user_id, stock_outs.user_id) as owner_id'), DB::raw("sum(case when UPPER(products.brand) LIKE '%APPLE%' OR UPPER(products.brand) LIKE '%IPHONE%' then 1 else 0 end) as iphone_units"), DB::raw("sum(case when UPPER(products.brand) NOT LIKE '%APPLE%' AND UPPER(products.brand) NOT LIKE '%IPHONE%' and products.brand is not null then 1 else 0 end) as android_units"))->groupBy('owner_id')->get()->keyBy('owner_id');
                    $nhpStatsQuery = (clone $salesBase)->leftJoin('stock_out_non_hp_items', 'stock_outs.id', '=', 'stock_out_non_hp_items.stock_out_id')->select(DB::raw('COALESCE(stock_outs.inventory_user_id, stock_outs.user_id) as owner_id'), DB::raw("sum(stock_out_non_hp_items.quantity) as non_hp_units"))->groupBy('owner_id')->get()->keyBy('owner_id');

                    // Activity Unit breakdown (IMEI + Non-HP)
                    $activityItemQuery = (clone $baseQuery)->whereIn('stock_outs.category', ['refund', 'tukar_tambah', 'downgrade', 'angkat_barang', 'tukar_unit', 'retur', 'balancing'])
                        ->leftJoin('stock_out_items', 'stock_outs.id', '=', 'stock_out_items.stock_out_id')
                        ->select(
                            DB::raw('COALESCE(stock_outs.inventory_user_id, stock_outs.user_id) as owner_id'),
                            DB::raw("sum(case when stock_outs.category = 'tukar_unit' then 1 else 0 end) as tu_imei"),
                            DB::raw("sum(case when stock_outs.category = 'tukar_tambah' then 1 else 0 end) as tt_imei"),
                            DB::raw("sum(case when stock_outs.category = 'downgrade' then 1 else 0 end) as dw_imei"),
                            DB::raw("sum(case when stock_outs.category = 'angkat_barang' then 1 else 0 end) as ab_imei"),
                            DB::raw("sum(case when stock_outs.category = 'refund' then 1 else 0 end) as rf_imei"),
                            DB::raw("sum(case when stock_outs.category = 'retur' then 1 else 0 end) as rt_imei"),
                            DB::raw("count(distinct case when stock_outs.category = 'balancing' then stock_outs.id end) as bl_imei")
                        )->groupBy('owner_id')->get()->keyBy('owner_id');

                    $activityNhpQuery = (clone $baseQuery)->whereIn('stock_outs.category', ['refund', 'tukar_tambah', 'downgrade', 'angkat_barang', 'tukar_unit', 'retur', 'balancing'])
                        ->leftJoin('stock_out_non_hp_items', 'stock_outs.id', '=', 'stock_out_non_hp_items.stock_out_id')
                        ->select(
                            DB::raw('COALESCE(stock_outs.inventory_user_id, stock_outs.user_id) as owner_id'),
                            DB::raw("sum(case when stock_outs.category = 'tukar_unit' then stock_out_non_hp_items.quantity else 0 end) as tu_nhp"),
                            DB::raw("sum(case when stock_outs.category = 'tukar_tambah' then stock_out_non_hp_items.quantity else 0 end) as tt_nhp"),
                            DB::raw("sum(case when stock_outs.category = 'downgrade' then stock_out_non_hp_items.quantity else 0 end) as dw_nhp"),
                            DB::raw("sum(case when stock_outs.category = 'angkat_barang' then stock_out_non_hp_items.quantity else 0 end) as ab_nhp"),
                            DB::raw("sum(case when stock_outs.category = 'refund' then stock_out_non_hp_items.quantity else 0 end) as rf_nhp"),
                            DB::raw("sum(case when stock_outs.category = 'retur' then stock_out_non_hp_items.quantity else 0 end) as rt_nhp")
                        )->groupBy('owner_id')->get()->keyBy('owner_id');

                    $transactions = (clone $baseQuery)
                        ->whereIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), $normalizedSalesCategories)
                        ->leftJoin('users as owners', function ($join) {
                            $join->on('owners.id', '=', DB::raw('COALESCE(stock_outs.inventory_user_id, stock_outs.user_id)'));
                        })->select(
                            'owners.id as owner_id',
                            'owners.name as cs_name',
                            'owners.full_name as full_name',
                            'owners.photo as photo',
                            'owners.photo_inventory as photo_inv',
                            'stock_outs.receipt_id',
                            'stock_outs.category',
                            'stock_outs.selling_price',
                            'stock_outs.paid_amount',
                            'stock_outs.total_discount',
                            'stock_outs.notes',
                            'stock_outs.sales_account'
                        )->get();

                    $exchangeMaps = self::fetchExchangeMaps($transactions);
                    $ttMap = $exchangeMaps['tt'];
                    $dgMap = $exchangeMaps['dg'];

                    $ownerGroups = [];

                    foreach ($transactions as $tx) {
                        $ownerId = $tx->owner_id ?? 0;
                        if (!$ownerId)
                            continue;
                        if (!isset($ownerGroups[$ownerId])) {
                            $ownerGroups[$ownerId] = [
                                'owner_id' => $ownerId,
                                'cs_name' => $tx->cs_name ?? 'Unknown',
                                'full_name' => $tx->full_name,
                                'photo' => $tx->photo,
                                'photo_inv' => $tx->photo_inv,
                                'grand_total' => 0.0,
                                'total_omset' => 0.0,
                                'total_activity_rp' => 0.0,
                            ];
                        }

                        $notes = strtolower($tx->notes ?? '');
                        $sa = strtolower($tx->sales_account ?? '');
                        $cat = strtolower(str_replace(' ', '_', $tx->category ?? ''));
                        if ($cat === 'cancel_penjualan') continue;
                        $price = $cat === 'balancing' ? (float) ($tx->selling_price ?? 0) : (in_array($cat, ['dp', 'pelunasan_dp']) ? max(0, abs((float) ($tx->paid_amount ?? 0))) : max(0, abs((float) ($tx->selling_price ?? 0))));
                        $cleanReceipt = strtolower(trim((string) ($tx->receipt_id ?? '')));

                        $saleType = 'ignored';
                        if ($cat === 'tukar_tambah' || str_contains($notes, 'tukar tambah') || str_contains($notes, 'tukar_tambah') || str_contains($sa, 'tukar tambah') || str_contains($sa, 'tukar_tambah')) {
                            $saleType = 'tukar_tambah';
                        } elseif (in_array($cat, ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'pos', 'sale', 'bundling', 'brand_ambassador', 'event_/_sponsorship', 'event_sponsorship', 'dp', 'pelunasan_dp'])) {
                            $saleType = 'base_sale';
                        } elseif (str_contains($notes, 'barang angkat') || str_contains($notes, 'angkat barang') || str_contains($notes, 'angkat_barang') || str_contains($sa, 'barang angkat') || str_contains($sa, 'angkat barang') || str_contains($sa, 'angkat_barang') || $cat === 'angkat_barang') {
                            $saleType = 'angkat_barang';
                        } elseif ($cat === 'downgrade' || str_contains($notes, 'downgrade') || str_contains($sa, 'downgrade')) {
                            $saleType = 'downgrade';
                        } elseif ($cat === 'refund' || str_contains($notes, 'refund') || str_contains($sa, 'refund')) {
                            $saleType = 'refund';
                        } elseif ($cat === 'balancing') {
                            $saleType = 'balancing';
                        }

                        if ($saleType === 'base_sale') {
                            $ownerGroups[$ownerId]['total_omset'] += $price;
                            $ownerGroups[$ownerId]['grand_total'] += $price;
                        } elseif ($saleType === 'tukar_tambah') {
                            $ttRec = $ttMap[$cleanReceipt] ?? null;
                            $outPrice = floatval($ttRec->outgoing_price ?? 0);
                            if ($outPrice <= 0) {
                                $outPrice = $price;
                            }
                            $inPrice = floatval($ttRec->incoming_cost_price ?? 0);
                            if ($inPrice <= 0) {
                                $inPrice = max(0, $outPrice - $price);
                            }
                            $ownerGroups[$ownerId]['total_omset'] += $outPrice;
                            $ownerGroups[$ownerId]['grand_total'] += ($outPrice - $inPrice);

                            $inTtVal = $outPrice - $price;
                            if ($inTtVal > 0) {
                                $ownerGroups[$ownerId]['total_activity_rp'] += $inTtVal;
                            }
                        } elseif ($saleType === 'downgrade') {
                            $dgRec = $dgMap[$cleanReceipt] ?? null;
                            $outDg = floatval($dgRec->outgoing_price ?? 0);
                            $inDg = floatval($dgRec->incoming_cost_price ?? 0);
                            if ($outDg > 0 || $inDg > 0) {
                                $ownerGroups[$ownerId]['total_omset'] += $outDg;
                                $ownerGroups[$ownerId]['grand_total'] += ($outDg - $inDg);
                                $ownerGroups[$ownerId]['total_activity_rp'] += ($outDg - $inDg);
                            } else {
                                $ownerGroups[$ownerId]['grand_total'] -= $price;
                                $ownerGroups[$ownerId]['total_activity_rp'] += $price;
                            }
                        } elseif ($saleType === 'refund' || $saleType === 'angkat_barang') {
                            $ownerGroups[$ownerId]['grand_total'] -= $price;
                            $ownerGroups[$ownerId]['total_activity_rp'] += $price;
                        } elseif ($saleType === 'balancing') {
                            $ownerGroups[$ownerId]['total_omset'] += $price;
                            $ownerGroups[$ownerId]['grand_total'] += $price;
                            $ownerGroups[$ownerId]['total_activity_rp'] += abs($price);
                        }
                    }

                    $mainStats = collect(array_map(function ($g) {
                        return (object) $g;
                    }, array_values($ownerGroups)));

                    return $mainStats->map(function ($stat) use ($itemStatsQuery, $nhpStatsQuery, $activityItemQuery, $activityNhpQuery, $hpBreakdown, $nhpBreakdown) {
                        $items = $itemStatsQuery->get($stat->owner_id);
                        $nhp = $nhpStatsQuery->get($stat->owner_id);
                        $actItems = $activityItemQuery->get($stat->owner_id);
                        $actNhp = $activityNhpQuery->get($stat->owner_id);

                        $stat->total_tu = (int) ($actItems->tu_imei ?? 0) + (int) ($actNhp->tu_nhp ?? 0);
                        $stat->total_tt = (int) ($actItems->tt_imei ?? 0) + (int) ($actNhp->tt_nhp ?? 0);
                        $stat->total_dw = (int) ($actItems->dw_imei ?? 0) + (int) ($actNhp->dw_nhp ?? 0);
                        $stat->total_ab = (int) ($actItems->ab_imei ?? 0) + (int) ($actNhp->ab_nhp ?? 0);
                        $stat->total_refund = (int) ($actItems->rf_imei ?? 0) + (int) ($actNhp->rf_nhp ?? 0);
                        $stat->total_retur = (int) ($actItems->rt_imei ?? 0) + (int) ($actNhp->rt_nhp ?? 0);
                        $stat->total_balancing = (int) ($actItems->bl_imei ?? 0);
                        $iphone = (int) ($items->iphone_units ?? 0);
                        $android = (int) ($items->android_units ?? 0);
                        $nonHp = (int) ($nhp->non_hp_units ?? 0);

                        $breakdown = ($hpBreakdown->get($stat->owner_id) ?? collect())->map(function ($b) {
                            return [
                                'brand' => $b->brand,
                                'name' => $b->name,
                                'condition' => $b->condition,
                                'storage' => $b->storage,
                                'distributor' => $b->distributor,
                                'qty' => (int) $b->qty,
                                'category' => $b->category,
                                'is_hp' => true
                            ];
                        })->concat(($nhpBreakdown->get($stat->owner_id) ?? collect())->map(function ($b) {
                            return [
                                'brand' => $b->brand,
                                'name' => $b->name,
                                'condition' => 'new',
                                'storage' => null,
                                'distributor' => $b->distributor,
                                'qty' => (int) $b->qty,
                                'category' => $b->category,
                                'is_hp' => false
                            ];
                        }));

                        return [
                            'owner_id' => $stat->owner_id,
                            'cs_name' => $stat->cs_name ?? 'Unknown',
                            'photo' => $stat->photo ?? $stat->photo_inv,
                            'grand_total' => (float) $stat->grand_total,
                            'total_omset' => (float) ($stat->total_omset ?? 0),
                            'total_activity_rp' => (float) $stat->total_activity_rp,
                            'total_tu' => (int) $stat->total_tu,
                            'total_tt' => (int) $stat->total_tt,
                            'total_dw' => (int) $stat->total_dw,
                            'total_ab' => (int) $stat->total_ab,
                            'total_refund' => (int) $stat->total_refund,
                            'total_retur' => (int) $stat->total_retur,
                            'total_balancing' => (int) $stat->total_balancing,
                            'iphone_units' => $iphone,
                            'android_units' => $android,
                            'non_hp_units' => $nonHp,
                            'total_sales' => $iphone + $android + $nonHp,
                            'breakdown' => $breakdown->values()
                        ];
                    });
                },

                // 4. Daily History
                function () use ($isLite, $startDate, $endDate, $salesCategories, $branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedLocationType, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $isAnalist) {
                    if ($isLite) return [];
                    $startTS = $startDate . ' 05:00:00';
                    $endTS = date('Y-m-d', strtotime($endDate . ' +1 day')) . ' 04:59:59';

                    $normalizedCategories = array_unique(array_map(fn($c) => strtolower(str_replace(' ', '_', $c)), $salesCategories));
                    $baseQuery = DB::table('stock_outs')
                        ->leftJoin('users', 'stock_outs.user_id', '=', 'users.id')
                        ->whereIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), $normalizedCategories)
                        ->whereNull('stock_outs.deleted_at')
                        ->where(function ($q) use ($startDate, $endDate, $startTS, $endTS) {
                            $q->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                /* ->orWhereBetween('stock_outs.created_at', [$startTS, $endTS]) */ ;
                        })
                        ->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                            if ($requestedBranchId) {
                                $q->where(function ($sq) use ($requestedBranchId) {
                                    $sq->where('stock_outs.branch_id', $requestedBranchId)
                                        ->orWhere('users.branch_id', $requestedBranchId);
                                });
                            } elseif ($requestedOnlineShopId) {
                                $q->where(function ($sq) use ($requestedOnlineShopId) {
                                    $sq->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                                        ->orWhere('users.online_shop_id', $requestedOnlineShopId);
                                });
                            } elseif ($requestedWarehouseId) {
                                $q->where(function ($sq) use ($requestedWarehouseId) {
                                    $sq->where('stock_outs.warehouse_id', $requestedWarehouseId)
                                        ->orWhere('users.warehouse_id', $requestedWarehouseId);
                                });
                            } elseif ($requestedDistributorId) {
                                $q->where('users.distributor_id', $requestedDistributorId);
                            } else {
                                $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                                    if (!empty($branchIds)) {
                                        $sub->orWhereIn('stock_outs.branch_id', $branchIds)
                                            ->orWhereIn('users.branch_id', $branchIds);
                                    }
                                    if (!empty($onlineShopIds)) {
                                        $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds)
                                            ->orWhereIn('users.online_shop_id', $onlineShopIds);
                                    }
                                    if (!empty($warehouseIds)) {
                                        $sub->orWhereIn('stock_outs.warehouse_id', $warehouseIds)
                                            ->orWhereIn('users.warehouse_id', $warehouseIds);
                                    }
                                    if (!empty($distributorIds)) {
                                        $sub->orWhereIn('users.distributor_id', $distributorIds);
                                    }
                                });
                            }
                        });

                    $hpStats = (clone $baseQuery)->leftJoin('stock_out_items', 'stock_outs.id', '=', 'stock_out_items.stock_out_id')
                        ->leftJoin('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')
                        ->leftJoin('products', 'product_details.product_id', '=', 'products.id')
                        ->whereNotIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), ['refund', 'angkat_barang', 'tukar_unit', 'downgrade'])
                        ->select(
                            DB::raw("COALESCE(stock_outs.reporting_date, CAST(stock_outs.created_at - INTERVAL '5 hours' AS DATE)) as reporting_date"),
                            DB::raw("sum(case when (UPPER(products.brand) LIKE '%APPLE%' OR UPPER(products.brand) LIKE '%IPHONE%' OR UPPER(products.name) LIKE '%IPHONE%') then 1 else 0 end) as iphone_units"),
                            DB::raw("sum(case when UPPER(products.brand) NOT LIKE '%APPLE%' AND UPPER(products.brand) NOT LIKE '%IPHONE%' and products.brand is not null then 1 else 0 end) as android_units")
                        )
                        ->groupBy(DB::raw("COALESCE(stock_outs.reporting_date, CAST(stock_outs.created_at - INTERVAL '5 hours' AS DATE))"))->get()->keyBy('reporting_date');

                    $nhpStats = (clone $baseQuery)->leftJoin('stock_out_non_hp_items', 'stock_outs.id', '=', 'stock_out_non_hp_items.stock_out_id')
                        ->whereNotIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), ['refund', 'angkat_barang', 'tukar_unit', 'downgrade'])
                        ->select(
                            DB::raw("COALESCE(stock_outs.reporting_date, CAST(stock_outs.created_at - INTERVAL '5 hours' AS DATE)) as reporting_date"),
                            DB::raw("sum(stock_out_non_hp_items.quantity) as non_hp_units")
                        )
                        ->groupBy(DB::raw("COALESCE(stock_outs.reporting_date, CAST(stock_outs.created_at - INTERVAL '5 hours' AS DATE))"))->get()->keyBy('reporting_date');

                    $transactions = (clone $baseQuery)->select(
                        'stock_outs.id',
                        'stock_outs.category',
                        'stock_outs.receipt_id',
                        'stock_outs.reporting_date',
                        'stock_outs.created_at',
                        'stock_outs.selling_price',
                        'stock_outs.paid_amount',
                        'stock_outs.total_discount',
                        'stock_outs.notes',
                        'stock_outs.sales_account'
                    )->get();

                    $exchangeMaps = self::fetchExchangeMaps($transactions);
                    $ttMap = $exchangeMaps['tt'];
                    $dgMap = $exchangeMaps['dg'];

                    $dailyStats = [];

                    foreach ($transactions as $tx) {
                        $date = $tx->reporting_date;
                        if (!$date) {
                            $date = date('Y-m-d', strtotime($tx->created_at . ' -5 hours'));
                        }

                        if (!isset($dailyStats[$date])) {
                            $dailyStats[$date] = [
                                'total_omset' => 0.0,
                                'omset_bersih' => 0.0,
                            ];
                        }

                        $notes = strtolower($tx->notes ?? '');
                        $sa = strtolower($tx->sales_account ?? '');
                        $cat = strtolower(str_replace(' ', '_', $tx->category ?? ''));
                        if ($cat === 'cancel_penjualan') continue;
                        $price = $cat === 'balancing' ? (float) ($tx->selling_price ?? 0) : (in_array($cat, ['dp', 'pelunasan_dp']) ? max(0, abs((float) ($tx->paid_amount ?? 0))) : max(0, abs((float) ($tx->selling_price ?? 0))));
                        $cleanReceipt = strtolower(trim((string) ($tx->receipt_id ?? '')));

                        $saleType = 'ignored';
                        if ($cat === 'tukar_tambah' || str_contains($notes, 'tukar tambah') || str_contains($notes, 'tukar_tambah') || str_contains($sa, 'tukar tambah') || str_contains($sa, 'tukar_tambah')) {
                            $saleType = 'tukar_tambah';
                        } elseif (in_array($cat, ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'pos', 'sale', 'bundling', 'brand_ambassador', 'event_/_sponsorship', 'event_sponsorship', 'dp', 'pelunasan_dp'])) {
                            $saleType = 'base_sale';
                        } elseif (str_contains($notes, 'barang angkat') || str_contains($notes, 'angkat barang') || str_contains($notes, 'angkat_barang') || str_contains($sa, 'barang angkat') || str_contains($sa, 'angkat barang') || str_contains($sa, 'angkat_barang') || $cat === 'angkat_barang') {
                            $saleType = 'angkat_barang';
                        } elseif ($cat === 'downgrade' || str_contains($notes, 'downgrade') || str_contains($sa, 'downgrade')) {
                            $saleType = 'downgrade';
                        } elseif ($cat === 'refund' || str_contains($notes, 'refund') || str_contains($sa, 'refund')) {
                            $saleType = 'refund';
                        } elseif ($cat === 'balancing') {
                            $saleType = 'balancing';
                        }

                        if ($saleType === 'base_sale') {
                            $dailyStats[$date]['total_omset'] += $price;
                            $dailyStats[$date]['omset_bersih'] += $price;
                        } elseif ($saleType === 'tukar_tambah') {
                            $ttRec = $ttMap[$cleanReceipt] ?? null;
                            $outPrice = floatval($ttRec->outgoing_price ?? 0);
                            if ($outPrice <= 0) {
                                $outPrice = $price;
                            }
                            $inPrice = floatval($ttRec->incoming_cost_price ?? 0);
                            if ($inPrice <= 0) {
                                $inPrice = max(0, $outPrice - $price);
                            }
                            $dailyStats[$date]['total_omset'] += $outPrice;
                            $dailyStats[$date]['omset_bersih'] += ($outPrice - $inPrice);
                        } elseif ($saleType === 'downgrade') {
                            $dgRec = $dgMap[$cleanReceipt] ?? null;
                            $outDg = floatval($dgRec->outgoing_price ?? 0);
                            $inDg = floatval($dgRec->incoming_cost_price ?? 0);

                            if ($outDg > 0 || $inDg > 0) {
                                $dailyStats[$date]['total_omset'] += $outDg;
                                $dailyStats[$date]['omset_bersih'] += ($outDg - $inDg);
                            } else {
                                $dailyStats[$date]['omset_bersih'] -= $price;
                            }
                        } elseif ($saleType === 'refund' || $saleType === 'angkat_barang') {
                            $dailyStats[$date]['omset_bersih'] -= $price;
                        } elseif ($saleType === 'balancing') {
                            $dailyStats[$date]['total_omset'] += $price;
                            $dailyStats[$date]['omset_bersih'] += $price;
                        }
                    }

                    krsort($dailyStats);

                    $mappedStats = [];
                    foreach ($dailyStats as $date => $stats) {
                        $hp = $hpStats->get($date);
                        $nhp = $nhpStats->get($date);
                        $iphone = (int) ($hp->iphone_units ?? 0);
                        $android = (int) ($hp->android_units ?? 0);
                        $nonHp = (int) ($nhp->non_hp_units ?? 0);

                        $mappedStats[] = [
                            'reporting_date' => $date,
                            'total_omset' => $stats['total_omset'],
                            'omset_bersih' => $stats['omset_bersih'],
                            'iphone_units' => $iphone,
                            'android_units' => $android,
                            'non_hp_units' => $nonHp,
                            'total_units' => $iphone + $android + $nonHp
                        ];
                    }

                    return collect($mappedStats);
                },

                // 5. Type Stats
                function () use ($isLite, $successCategories, $startDate, $endDate, $branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $isAnalist) {
                    if ($isLite) return [];
                    $startTS = $startDate . ' 05:00:00';
                    $endTS = date('Y-m-d', strtotime($endDate . ' +1 day')) . ' 04:59:59';

                    $applyQueryFilters = function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                        if ($requestedBranchId) {
                            $q->where(function ($sq) use ($requestedBranchId) {
                                $sq->where('stock_outs.branch_id', $requestedBranchId)
                                    ->orWhere('users.branch_id', $requestedBranchId);
                            });
                        } elseif ($requestedOnlineShopId) {
                            $q->where(function ($sq) use ($requestedOnlineShopId) {
                                $sq->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                                    ->orWhere('users.online_shop_id', $requestedOnlineShopId);
                            });
                        } elseif ($requestedWarehouseId) {
                            $q->where(function ($sq) use ($requestedWarehouseId) {
                                $sq->where('stock_outs.warehouse_id', $requestedWarehouseId)
                                    ->orWhere('users.warehouse_id', $requestedWarehouseId);
                            });
                        } elseif ($requestedDistributorId) {
                            $q->whereExists(fn($sub) => $sub->select(DB::raw(1))->from('users')->whereRaw("users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id")->where('users.distributor_id', $requestedDistributorId));
                        } else {
                            $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                                if (!empty($branchIds)) {
                                    $sub->orWhereIn('stock_outs.branch_id', $branchIds)
                                        ->orWhereIn('users.branch_id', $branchIds);
                                }
                                if (!empty($onlineShopIds)) {
                                    $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds)
                                        ->orWhereIn('users.online_shop_id', $onlineShopIds);
                                }
                                if (!empty($warehouseIds)) {
                                    $sub->orWhereIn('stock_outs.warehouse_id', $warehouseIds)
                                        ->orWhereIn('users.warehouse_id', $warehouseIds);
                                }
                                if (!empty($distributorIds)) {
                                    $sub->orWhereExists(fn($ssq) => $ssq->select(DB::raw(1))->from('users')->whereRaw("users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id")->whereIn('users.distributor_id', $distributorIds));
                                }
                            });
                        }
                    };

                    $hp = DB::table('stock_out_items')
                        ->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')
                        ->join('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')
                        ->join('products', 'product_details.product_id', '=', 'products.id')
                        ->join('users', 'stock_outs.user_id', '=', 'users.id')
                        ->whereIn('stock_outs.category', $successCategories)
                        ->whereNull('stock_outs.deleted_at')
                        ->where(function ($q) use ($startDate, $endDate, $startTS, $endTS) {
                            $q->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                /* ->orWhereBetween('stock_outs.created_at', [$startTS, $endTS]) */ ;
                        })
                        ->where(fn($q) => $applyQueryFilters($q))
                        ->select('products.name', 'products.brand', DB::raw('count(*) as qty'))
                        ->groupBy('products.name', 'products.brand');

                    $nhp = DB::table('stock_out_non_hp_items')
                        ->join('stock_outs', 'stock_out_non_hp_items.stock_out_id', '=', 'stock_outs.id')
                        ->join('products', 'stock_out_non_hp_items.product_id', '=', 'products.id')
                        ->join('users', 'stock_outs.user_id', '=', 'users.id')
                        ->whereIn('stock_outs.category', $successCategories)
                        ->whereNull('stock_outs.deleted_at')
                        ->where(function ($q) use ($startDate, $endDate, $startTS, $endTS) {
                            $q->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                /* ->orWhereBetween('stock_outs.created_at', [$startTS, $endTS]) */ ;
                        })
                        ->where(fn($q) => $applyQueryFilters($q))
                        ->select('products.name', 'products.brand', DB::raw('sum(quantity) as qty'))
                        ->groupBy('products.name', 'products.brand');

                    return $hp->get()->concat($nhp->get())->groupBy(fn($i) => $i->brand . '|' . $i->name)->map(function ($group) {
                        return (object) ['brand' => $group[0]->brand, 'name' => $group[0]->name, 'qty' => $group->sum('qty')];
                    })->values();
                },

                // 6. Condition Stats
                function () use ($isLite, $successCategories, $startDate, $endDate, $branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $isAnalist) {
                    if ($isLite) return [];
                    $startTS = $startDate . ' 05:00:00';
                    $endTS = date('Y-m-d', strtotime($endDate . ' +1 day')) . ' 04:59:59';

                    $applyQueryFilters = function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                        if ($requestedBranchId) {
                            $q->where(function ($sq) use ($requestedBranchId) {
                                $sq->where('stock_outs.branch_id', $requestedBranchId)
                                    ->orWhere('users.branch_id', $requestedBranchId);
                            });
                        } elseif ($requestedOnlineShopId) {
                            $q->where(function ($sq) use ($requestedOnlineShopId) {
                                $sq->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                                    ->orWhere('users.online_shop_id', $requestedOnlineShopId);
                            });
                        } elseif ($requestedWarehouseId) {
                            $q->where(function ($sq) use ($requestedWarehouseId) {
                                $sq->where('stock_outs.warehouse_id', $requestedWarehouseId)
                                    ->orWhere('users.warehouse_id', $requestedWarehouseId);
                            });
                        } elseif ($requestedDistributorId) {
                            $q->whereExists(fn($sub) => $sub->select(DB::raw(1))->from('users')->whereRaw("users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id")->where('users.distributor_id', $requestedDistributorId));
                        } else {
                            $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                                if (!empty($branchIds)) {
                                    $sub->orWhereIn('stock_outs.branch_id', $branchIds)
                                        ->orWhereIn('users.branch_id', $branchIds);
                                }
                                if (!empty($onlineShopIds)) {
                                    $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds)
                                        ->orWhereIn('users.online_shop_id', $onlineShopIds);
                                }
                                if (!empty($warehouseIds)) {
                                    $sub->orWhereIn('stock_outs.warehouse_id', $warehouseIds)
                                        ->orWhereIn('users.warehouse_id', $warehouseIds);
                                }
                                if (!empty($distributorIds)) {
                                    $sub->orWhereExists(fn($ssq) => $ssq->select(DB::raw(1))->from('users')->whereRaw("users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id")->whereIn('users.distributor_id', $distributorIds));
                                }
                            });
                        }
                    };

                    $hp = DB::table('stock_out_items')
                        ->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')
                        ->join('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')
                        ->join('users', 'stock_outs.user_id', '=', 'users.id')
                        ->whereIn('stock_outs.category', $successCategories)
                        ->whereNull('stock_outs.deleted_at')
                        ->where(function ($q) use ($startDate, $endDate, $startTS, $endTS) {
                            $q->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                /* ->orWhereBetween('stock_outs.created_at', [$startTS, $endTS]) */ ;
                        })
                        ->where(fn($q) => $applyQueryFilters($q))
                        ->select('product_details.condition', DB::raw('count(*) as qty'))
                        ->groupBy('product_details.condition');

                    $nhp = DB::table('stock_out_non_hp_items')
                        ->join('stock_outs', 'stock_out_non_hp_items.stock_out_id', '=', 'stock_outs.id')
                        ->join('users', 'stock_outs.user_id', '=', 'users.id')
                        ->whereIn('stock_outs.category', $successCategories)
                        ->whereNull('stock_outs.deleted_at')
                        ->where(function ($q) use ($startDate, $endDate, $startTS, $endTS) {
                            $q->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                /* ->orWhereBetween('stock_outs.created_at', [$startTS, $endTS]) */ ;
                        })
                        ->where(fn($q) => $applyQueryFilters($q))
                        ->select(DB::raw("'new' as condition"), DB::raw('sum(quantity) as qty'))
                        ->groupBy('condition');

                    return $hp->get()->concat($nhp->get())->groupBy('condition')->map(function ($group) {
                        return (object) ['condition' => $group[0]->condition, 'qty' => $group->sum('qty')];
                    })->values();
                },

                // 7. Distributor Stats
                function () use ($isLite, $successCategories, $startDate, $endDate, $branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $isAnalist) {
                    if ($isLite) return [];
                    $startTS = $startDate . ' 05:00:00';
                    $endTS = date('Y-m-d', strtotime($endDate . ' +1 day')) . ' 04:59:59';

                    $applyQueryFilters = function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                        if ($requestedBranchId) {
                            $q->where(function ($sq) use ($requestedBranchId) {
                                $sq->where('stock_outs.branch_id', $requestedBranchId)
                                    ->orWhere('users.branch_id', $requestedBranchId);
                            });
                        } elseif ($requestedOnlineShopId) {
                            $q->where(function ($sq) use ($requestedOnlineShopId) {
                                $sq->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                                    ->orWhere('users.online_shop_id', $requestedOnlineShopId);
                            });
                        } elseif ($requestedWarehouseId) {
                            $q->where(function ($sq) use ($requestedWarehouseId) {
                                $sq->where('stock_outs.warehouse_id', $requestedWarehouseId)
                                    ->orWhere('users.warehouse_id', $requestedWarehouseId);
                            });
                        } elseif ($requestedDistributorId) {
                            $q->whereExists(fn($sub) => $sub->select(DB::raw(1))->from('users')->whereRaw("users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id")->where('users.distributor_id', $requestedDistributorId));
                        } else {
                            $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                                if (!empty($branchIds)) {
                                    $sub->orWhereIn('stock_outs.branch_id', $branchIds)
                                        ->orWhereIn('users.branch_id', $branchIds);
                                }
                                if (!empty($onlineShopIds)) {
                                    $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds)
                                        ->orWhereIn('users.online_shop_id', $onlineShopIds);
                                }
                                if (!empty($warehouseIds)) {
                                    $sub->orWhereIn('stock_outs.warehouse_id', $warehouseIds)
                                        ->orWhereIn('users.warehouse_id', $warehouseIds);
                                }
                                if (!empty($distributorIds)) {
                                    $sub->orWhereExists(fn($ssq) => $ssq->select(DB::raw(1))->from('users')->whereRaw("users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id")->whereIn('users.distributor_id', $distributorIds));
                                }
                            });
                        }
                    };

                    $hp = DB::table('stock_out_items')
                        ->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')
                        ->join('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')
                        ->leftJoin('distributors', 'product_details.distributor_id', '=', 'distributors.id')
                        ->join('products', 'product_details.product_id', '=', 'products.id')
                        ->join('users', 'stock_outs.user_id', '=', 'users.id')
                        ->whereIn('stock_outs.category', $successCategories)
                        ->whereNull('stock_outs.deleted_at')
                        ->where(function ($q) use ($startDate, $endDate, $startTS, $endTS) {
                            $q->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                /* ->orWhereBetween('stock_outs.created_at', [$startTS, $endTS]) */ ;
                        })
                        ->where(fn($q) => $applyQueryFilters($q))
                        ->select(DB::raw("COALESCE(distributors.name, 'Tanpa Distributor') as distributor"), DB::raw('count(*) as qty'))
                        ->groupBy('distributor');

                    $nhp = DB::table('stock_out_non_hp_items')
                        ->join('stock_outs', 'stock_out_non_hp_items.stock_out_id', '=', 'stock_outs.id')
                        ->leftJoin('distributors', 'stock_out_non_hp_items.distributor_id', '=', 'distributors.id')
                        ->join('users', 'stock_outs.user_id', '=', 'users.id')
                        ->whereIn('stock_outs.category', $successCategories)
                        ->whereNull('stock_outs.deleted_at')
                        ->where(function ($q) use ($startDate, $endDate, $startTS, $endTS) {
                            $q->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                /* ->orWhereBetween('stock_outs.created_at', [$startTS, $endTS]) */ ;
                        })
                        ->where(fn($q) => $applyQueryFilters($q))
                        ->select(DB::raw("COALESCE(distributors.name, 'Tanpa Distributor') as distributor"), DB::raw('sum(quantity) as qty'))
                        ->groupBy('distributor');

                    return $hp->get()->concat($nhp->get())->groupBy('distributor')->map(function ($group) {
                        return (object) ['distributor' => $group[0]->distributor, 'qty' => $group->sum('qty')];
                    })->values();
                },

                // 8. Products Filter
                function () use ($isLite, $salesCategories, $startDate, $endDate, $branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                    if ($isLite) return [];
                    return DB::table('stock_out_items')->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')->join('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')->join('products', 'product_details.product_id', '=', 'products.id')->join('users', 'stock_outs.user_id', '=', 'users.id')->whereIn('stock_outs.category', $salesCategories)->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                        if ($requestedBranchId) {
                            $q->where('stock_outs.branch_id', $requestedBranchId);
                        } elseif ($requestedOnlineShopId) {
                            $q->where('stock_outs.online_shop_id', $requestedOnlineShopId);
                        } elseif ($requestedWarehouseId) {
                            $q->where('stock_outs.warehouse_id', $requestedWarehouseId);
                        } elseif ($requestedDistributorId) {
                            $q->where('users.distributor_id', $requestedDistributorId);
                        } else {
                            if (!empty($branchIds))
                                $q->orWhereIn('stock_outs.branch_id', $branchIds);
                            if (!empty($onlineShopIds))
                                $q->orWhereIn('stock_outs.online_shop_id', $onlineShopIds);
                            if (!empty($warehouseIds))
                                $q->orWhereIn('stock_outs.warehouse_id', $warehouseIds);
                            if (!empty($distributorIds))
                                $q->orWhereIn('users.distributor_id', $distributorIds);
                        }
                    })->select('products.id', 'products.name', 'products.brand')->distinct()->orderBy('products.name')->get();
                },

                // 9. Distributor Filter
                function () use ($isLite, $salesCategories, $startDate, $endDate, $branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                    if ($isLite) return [];
                    return DB::table('stock_out_items')->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')->join('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')->join('distributors', 'product_details.distributor_id', '=', 'distributors.id')->join('users', 'stock_outs.user_id', '=', 'users.id')->whereIn('stock_outs.category', $salesCategories)->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                        if ($requestedBranchId) {
                            $q->where('stock_outs.branch_id', $requestedBranchId);
                        } elseif ($requestedOnlineShopId) {
                            $q->where('stock_outs.online_shop_id', $requestedOnlineShopId);
                        } elseif ($requestedWarehouseId) {
                            $q->where('stock_outs.warehouse_id', $requestedWarehouseId);
                        } elseif ($requestedDistributorId) {
                            $q->where('users.distributor_id', $requestedDistributorId);
                        } else {
                            if (!empty($branchIds))
                                $q->orWhereIn('stock_outs.branch_id', $branchIds);
                            if (!empty($onlineShopIds))
                                $q->orWhereIn('stock_outs.online_shop_id', $onlineShopIds);
                            if (!empty($warehouseIds))
                                $q->orWhereIn('stock_outs.warehouse_id', $warehouseIds);
                            if (!empty($distributorIds))
                                $q->orWhereIn('users.distributor_id', $distributorIds);
                        }
                    })->select('distributors.id', 'distributors.name')->distinct()->orderBy('distributors.name')->get();
                },

                // 10. Unified Report Summary
                function () use ($isLite, $enableProfile, $salesCategories, $startDate, $endDate, $stockStartDate, $stockEndDate, $branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $requestedLocationType, $paymentMethods, $distributors, $productTypes, $isUnrestricted, $isAnalist, $isSuperAdmin, $currentRoles, $isInventoryRole, $userId, $userName) {
                    try {
                        $__profActive = $enableProfile;
                        $__profBlock = null;
                        $__profStats = [];
                        $__profStart = 0.0;
                        $__profBegin = function (string $name) use ($__profActive, &$__profBlock, &$__profStats, &$__profStart) {
                            if (!$__profActive) return;
                            $__profBlock = $name;
                            $__profStats[$name] = ['duration_ms' => 0.0, 'sql_count' => 0, 'sql_ms' => 0.0, 'php_ms' => 0.0];
                            if ($name === 'nhpQuery+inventory_logs') {
                                $__profStats[$name]['chunk_sql_count'] = 0;
                                $__profStats[$name]['chunk_sql_ms'] = 0.0;
                                $__profStats[$name]['inventory_logs_sql_count'] = 0;
                                $__profStats[$name]['inventory_logs_sql_ms'] = 0.0;
                            }
                            $__profStart = microtime(true);
                        };
                        $__profEnd = function () use ($__profActive, &$__profBlock, &$__profStats, &$__profStart) {
                            if (!$__profActive || $__profBlock === null) return;
                            $dur = round((microtime(true) - $__profStart) * 1000, 2);
                            $sqlMs = round($__profStats[$__profBlock]['sql_ms'], 2);
                            $__profStats[$__profBlock]['duration_ms'] = $dur;
                            $__profStats[$__profBlock]['sql_ms'] = $sqlMs;
                            $__profStats[$__profBlock]['php_ms'] = round(max(0.0, $dur - $sqlMs), 2);
                            if ($__profBlock === 'nhpQuery+inventory_logs') {
                                $__profStats[$__profBlock]['chunk_sql_ms'] = round($__profStats[$__profBlock]['chunk_sql_ms'], 2);
                                $__profStats[$__profBlock]['inventory_logs_sql_ms'] = round($__profStats[$__profBlock]['inventory_logs_sql_ms'], 2);
                            }
                            $__profBlock = null;
                        };
                        if ($__profActive) {
                            DB::listen(function ($query) use (&$__profBlock, &$__profStats) {
                                if ($__profBlock === null || !isset($__profStats[$__profBlock])) return;
                                $t = (float) ($query->time ?? 0);
                                $__profStats[$__profBlock]['sql_count']++;
                                $__profStats[$__profBlock]['sql_ms'] += $t;
                                if ($__profBlock === 'nhpQuery+inventory_logs') {
                                    if (str_contains($query->sql, 'inventory_logs')) {
                                        $__profStats[$__profBlock]['inventory_logs_sql_count']++;
                                        $__profStats[$__profBlock]['inventory_logs_sql_ms'] += $t;
                                    } else {
                                        $__profStats[$__profBlock]['chunk_sql_count']++;
                                        $__profStats[$__profBlock]['chunk_sql_ms'] += $t;
                                    }
                                }
                            });
                        }
                        $allowedGlobalRoles = ['super_admin', 'analist', 'analis', 'owner', 'Owner', 'pimpinan', 'management', 'developer', 'pimpinan_pusat', 'audit'];
                        $isGlobalUnrestricted = !empty(array_intersect($allowedGlobalRoles, $currentRoles));

                        $applyLocalScope = function ($query) use ($startDate, $endDate, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $requestedLocationType, $branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $isGlobalUnrestricted, $isAnalist, $isSuperAdmin, $isInventoryRole, $userId, $userName) {
                            $startTS = $startDate . ' 05:00:00';
                            $endTS = date('Y-m-d', strtotime($endDate . ' +1 day')) . ' 04:59:59';

                            $query->where(function ($q) use ($startDate, $endDate, $startTS, $endTS) {
                                $q->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                    /* ->orWhereBetween('stock_outs.created_at', [$startTS, $endTS]) */ ;
                            });

                            $query->whereNull('stock_outs.deleted_at');

                            if ($isInventoryRole) {
                                $query->where(function ($q) use ($userId) {
                                    $q->where('stock_outs.user_id', $userId)
                                        ->orWhere('stock_outs.inventory_user_id', $userId);
                                });
                            }

                            $query->where(function ($q) use ($requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $requestedLocationType, $branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $isGlobalUnrestricted, $isAnalist, $isSuperAdmin, $isInventoryRole) {
                                $scoper = function ($qq, $col, $val) {
                                    $qq->where("stock_outs.$col", $val);
                                };

                                if ($requestedBranchId) {
                                    $q->where(function ($sq) use ($requestedBranchId) {
                                        $sq->where('stock_outs.branch_id', $requestedBranchId)
                                            ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.branch_id')->whereExists(fn($sub) => $sub->select(DB::raw(1))->from('users')->whereRaw('users.id = stock_outs.user_id')->where('users.branch_id', $requestedBranchId)));
                                    });
                                } elseif ($requestedOnlineShopId) {
                                    $q->where(function ($sq) use ($requestedOnlineShopId) {
                                        $sq->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                                            ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.online_shop_id')->whereExists(fn($sub) => $sub->select(DB::raw(1))->from('users')->whereRaw('users.id = stock_outs.user_id')->where('users.online_shop_id', $requestedOnlineShopId)));
                                    });
                                } elseif ($requestedWarehouseId) {
                                    $q->where(function ($sq) use ($requestedWarehouseId) {
                                        $sq->where('stock_outs.warehouse_id', $requestedWarehouseId)
                                            ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.warehouse_id')->whereExists(fn($sub) => $sub->select(DB::raw(1))->from('users')->whereRaw('users.id = stock_outs.user_id')->where('users.warehouse_id', $requestedWarehouseId)));
                                    });
                                } elseif ($requestedDistributorId) {
                                    $q->whereExists(function ($sub) use ($requestedDistributorId) {
                                        $sub->select(DB::raw(1))
                                            ->from('users')
                                            ->whereRaw('users.id = stock_outs.user_id')
                                            ->where('users.distributor_id', $requestedDistributorId);
                                    });
                                } elseif ($isGlobalUnrestricted && !$isAnalist && !$isSuperAdmin) {
                                    // Superadmins/Owners (non-filtered) see everything of the requested type (if provided)
                                    if ($requestedLocationType === 'branch') {
                                        $q->whereNotNull('stock_outs.branch_id')
                                            ->orWhereExists(fn($sub) => $sub->select(DB::raw(1))->from('users')->whereRaw('users.id = stock_outs.user_id')->whereNotNull('users.branch_id'));
                                    } elseif ($requestedLocationType === 'online') {
                                        $q->whereNotNull('stock_outs.online_shop_id')
                                            ->orWhereExists(fn($sub) => $sub->select(DB::raw(1))->from('users')->whereRaw('users.id = stock_outs.user_id')->whereNotNull('users.online_shop_id'));
                                    }
                                } else {
                                    if ($isInventoryRole) {
                                        // Skip location restrictions if it's an inventory role, 
                                        // since they are already restricted to their own transactions above.
                                    } else {
                                        // Restricted users (Staff, Leaders, etc.) OR Filtered Unrestricted (Analist, SuperAdmin) use their accessible IDs
                                        $q->where(function ($sub) use ($branchIds, $onlineShopIds) {
                                            if (!empty($branchIds)) {
                                                $sub->orWhereIn('stock_outs.branch_id', $branchIds)
                                                    ->orWhere(fn($sq) => $sq->whereNull('stock_outs.branch_id')->whereExists(fn($s) => $s->select(DB::raw(1))->from('users')->whereRaw('(users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id)')->whereIn('users.branch_id', $branchIds)));
                                            }
                                            if (!empty($onlineShopIds)) {
                                                $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds)
                                                    ->orWhere(fn($sq) => $sq->whereNull('stock_outs.online_shop_id')->whereExists(fn($s) => $s->select(DB::raw(1))->from('users')->whereRaw('(users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id)')->whereIn('users.online_shop_id', $onlineShopIds)));
                                            }

                                            if (empty($branchIds) && empty($onlineShopIds)) {
                                                $sub->whereRaw('1=0');
                                            }
                                        });
                                    }
                                }
                            });
                        };

                        $applyStockScope = function ($q) use ($requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $branchIds, $onlineShopIds, $isGlobalUnrestricted, $isAnalist, $isSuperAdmin) {
                            $q->where(function ($sub) use ($requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $branchIds, $onlineShopIds, $isGlobalUnrestricted, $isAnalist, $isSuperAdmin) {
                                if ($requestedBranchId) {
                                    $sub->where('placement_id', $requestedBranchId)->whereRaw('LOWER(placement_type) LIKE ?', ['%branch%']);
                                } elseif ($requestedOnlineShopId) {
                                    $sub->where('placement_id', $requestedOnlineShopId)->whereRaw('LOWER(placement_type) LIKE ?', ['%online_shop%']);
                                } elseif ($requestedWarehouseId) {
                                    $sub->where('placement_id', $requestedWarehouseId)->whereRaw('LOWER(placement_type) LIKE ?', ['%warehouse%']);
                                } elseif ($requestedDistributorId) {
                                    $sub->where('placement_id', $requestedDistributorId)->whereRaw('LOWER(placement_type) LIKE ?', ['%distributor%']);
                                } elseif ($isGlobalUnrestricted && !$isAnalist && !$isSuperAdmin) {
                                    return;
                                } else {
                                    if (!empty($branchIds))
                                        $sub->orWhere(fn($iq) => $iq->whereIn('placement_id', $branchIds)->whereRaw('LOWER(placement_type) LIKE ?', ['%branch%']));
                                    if (!empty($onlineShopIds))
                                        $sub->orWhere(fn($iq) => $iq->whereIn('placement_id', $onlineShopIds)->whereRaw('LOWER(placement_type) LIKE ?', ['%online_shop%']));
                                }
                            });
                        };

                        $applyInScope = function ($q) use ($startDate, $endDate, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $branchIds, $onlineShopIds, $isGlobalUnrestricted, $isAnalist, $isSuperAdmin) {
                            $startTS = $startDate . ' 05:00:00';
                            $endTS = date('Y-m-d', strtotime($endDate . ' +1 day')) . ' 04:59:59';
                            $q->where(function ($qq) use ($startDate, $endDate, $startTS, $endTS) {
                                $qq->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                    /* ->orWhereBetween('stock_outs.created_at', [$startTS, $endTS]) */ ;
                            });
                            $q->where(function ($sub) use ($requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId, $branchIds, $onlineShopIds, $isGlobalUnrestricted, $isAnalist, $isSuperAdmin) {
                                if ($requestedBranchId)
                                    $sub->where('stock_outs.branch_id', $requestedBranchId);
                                elseif ($requestedOnlineShopId)
                                    $sub->where('stock_outs.online_shop_id', $requestedOnlineShopId);
                                elseif ($requestedWarehouseId)
                                    $sub->where('stock_outs.warehouse_id', $requestedWarehouseId);
                                elseif ($requestedDistributorId) {
                                    $sub->whereExists(function ($ss) use ($requestedDistributorId) {
                                        $ss->select(DB::raw(1))->from('users')->whereRaw('users.id = stock_outs.user_id')->where('users.distributor_id', $requestedDistributorId);
                                    });
                                } elseif ($isGlobalUnrestricted && !$isAnalist && !$isSuperAdmin) {
                                    return;
                                } else {
                                    if (!empty($branchIds)) {
                                        $sub->orWhereIn('stock_outs.branch_id', $branchIds)
                                            ->orWhereExists(fn($ss) => $ss->select(DB::raw(1))->from('users')->whereRaw('users.id = stock_outs.user_id')->whereIn('users.branch_id', $branchIds));
                                    }
                                    if (!empty($onlineShopIds)) {
                                        $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds)
                                            ->orWhereExists(fn($ss) => $ss->select(DB::raw(1))->from('users')->whereRaw('users.id = stock_outs.user_id')->whereIn('users.online_shop_id', $onlineShopIds));
                                    }
                                    if (!empty($distributorIds)) {
                                        $sub->orWhereExists(function ($ss) use ($distributorIds) {
                                            $ss->select(DB::raw(1))->from('users')->whereRaw('users.id = stock_outs.user_id')->whereIn('users.distributor_id', $distributorIds);
                                        });
                                    }
                                }
                            });
                        };


                        // 1. Total Omset & Payments (Memory-efficient aggregation)
                        $pQuery = DB::table('stock_outs');
                        $applyLocalScope($pQuery);

                        $pSums = [];

                        // Categories that count towards Omset (Revenue)
                        $omsetCategories = ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'pos', 'sale', 'SALE', 'POS', 'Sale', 'Pos', 'PENJUALAN_STORE', 'Penjualan_Store', 'tukar_unit', 'tukar_tambah', 'downgrade', 'bundling', 'cancel_penjualan', 'pelunasan_dp'];

                        $resolveActualCategory = function ($category, $notes, $salesAccount) {
                            $category = strtolower($category ?? '');
                            $notes = strtolower($notes ?? '');
                            $salesAccount = strtolower($salesAccount ?? '');

                            if (in_array($category, ['cancel_penjualan', 'kesalahan_input', 'retur'])) {
                                return $category;
                            }

                            // If it's a known transaction category, do NOT override with deductions by notes
                            if (in_array($category, [
                                'shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store',
                                'penjualan_online_toko', 'pos', 'sale', 'bundling', 'tukar_tambah',
                                'downgrade', 'tukar_unit', 'angkat_barang', 'refund', 'pelunasan_dp', 'dp'
                            ])) {
                                return $category;
                            }
                            if (str_contains($notes, 'barang angkat') || str_contains($notes, 'angkat barang') || str_contains($notes, 'angkat_barang') || str_contains($salesAccount, 'barang angkat') || str_contains($salesAccount, 'angkat barang') || str_contains($salesAccount, 'angkat_barang')) {
                                return 'angkat_barang';
                            }
                            if (str_contains($notes, 'downgrade') || str_contains($salesAccount, 'downgrade')) {
                                return 'downgrade';
                            }
                            if (str_contains($notes, 'tukar tambah') || str_contains($notes, 'tukar_tambah') || str_contains($salesAccount, 'tukar tambah') || str_contains($salesAccount, 'tukar_tambah')) {
                                return 'tukar_tambah';
                            }
                            if (str_contains($notes, 'refund') || str_contains($salesAccount, 'refund')) {
                                return 'refund';
                            }

                            return $category;
                        };

                        // Fetch transactions with notes and sales_account for correct classification
                        $__profBegin('rawStats');
                        $baseSalesOnly = 0;
                        $tradeSelisih = 0;
                        $deductions = 0;
                        $totalTradeOutgoing = 0;
                        $totalTradeIncoming = 0;
                        $totalDowngradeOutgoing = 0;
                        $totalDowngradeIncoming = 0;
                        $totalSudahDiaudit = 0;
                        $totalBelumDiaudit = 0;
                        $totalCancelGlobal = 0;
                        $totalBalancingGlobal = 0;
                        $totalTransaksi = 0;

                        if ($isLite) {
                            $catNormSql = "LOWER(REPLACE(COALESCE(stock_outs.category, ''), ' ', '_'))";
                            $notesLowerSql = "LOWER(COALESCE(stock_outs.notes, ''))";
                            $saLowerSql = "LOWER(COALESCE(stock_outs.sales_account, ''))";
                            $isBaseSaleSql = "{$catNormSql} IN ('shopee','orderan_online','penjualan_offline','penjualan_store','penjualan_online_toko','pos','sale','bundling','brand_ambassador','event_/_sponsorship','event_sponsorship','dp','pelunasan_dp')";
                            $isBalancingSql = "{$catNormSql} = 'balancing'";
                            $isCancelSql = "{$catNormSql} = 'cancel_penjualan'";
                            $isTtSql = "{$catNormSql} = 'tukar_tambah'";
                            $isAngkatSql = "({$catNormSql} = 'angkat_barang' OR {$notesLowerSql} LIKE '%barang angkat%' OR {$notesLowerSql} LIKE '%angkat barang%' OR {$notesLowerSql} LIKE '%angkat_barang%' OR {$saLowerSql} LIKE '%barang angkat%' OR {$saLowerSql} LIKE '%angkat barang%' OR {$saLowerSql} LIKE '%angkat_barang%')";
                            $isDowngradeSql = "({$catNormSql} = 'downgrade' OR {$notesLowerSql} LIKE '%downgrade%' OR {$saLowerSql} LIKE '%downgrade%')";
                            $isRefundSql = "({$catNormSql} = 'refund' OR {$notesLowerSql} LIKE '%refund%' OR {$saLowerSql} LIKE '%refund%')";
                            $noSplitSql = "(stock_outs.split_payments IS NULL OR stock_outs.split_payments::text = '' OR stock_outs.split_payments::text = 'null')";
                            $priceSql = "CASE WHEN {$isBalancingSql} THEN COALESCE(stock_outs.selling_price, 0) WHEN {$catNormSql} IN ('dp', 'pelunasan_dp') THEN ABS(COALESCE(stock_outs.paid_amount, 0)) ELSE ABS(COALESCE(stock_outs.selling_price, 0)) END";

                            $rawAggQuery = DB::table('stock_outs')
                                ->leftJoin(DB::raw('(SELECT DISTINCT stock_out_id FROM audit_answers) as aa'), 'aa.stock_out_id', '=', 'stock_outs.id')
                                ->whereIn('stock_outs.category', $salesCategories);
                            $applyLocalScope($rawAggQuery);

                            $aggRow = $rawAggQuery->selectRaw("
                                COUNT(*) as total_transaksi,
                                COUNT(*) FILTER (WHERE {$isCancelSql}) as total_cancel,
                                COUNT(*) FILTER (WHERE NOT ({$isCancelSql}) AND aa.stock_out_id IS NOT NULL) as total_sudah_diaudit,
                                COUNT(*) FILTER (WHERE NOT ({$isCancelSql}) AND aa.stock_out_id IS NULL) as total_belum_diaudit,
                                COUNT(*) FILTER (WHERE {$isBalancingSql}) as total_balancing,
                                COALESCE(SUM({$priceSql}) FILTER (WHERE NOT ({$isCancelSql}) AND NOT ({$isTtSql}) AND ({$isBaseSaleSql} OR {$isBalancingSql}) AND {$noSplitSql}), 0) as non_split_base_sales,
                                COALESCE(SUM({$priceSql}) FILTER (WHERE NOT ({$isCancelSql}) AND NOT ({$isTtSql}) AND NOT ({$isBaseSaleSql}) AND NOT ({$isBalancingSql}) AND NOT ({$isAngkatSql}) AND NOT ({$isDowngradeSql}) AND ({$isRefundSql}) AND {$noSplitSql}), 0) +
                                COALESCE(SUM({$priceSql}) FILTER (WHERE NOT ({$isCancelSql}) AND NOT ({$isTtSql}) AND NOT ({$isBaseSaleSql}) AND NOT ({$isBalancingSql}) AND ({$isAngkatSql}) AND {$noSplitSql}), 0) as non_split_deductions
                            ")->first();

                            $totalTransaksi = (int) ($aggRow->total_transaksi ?? 0);
                            $totalCancelGlobal = (int) ($aggRow->total_cancel ?? 0);
                            $totalSudahDiaudit = (int) ($aggRow->total_sudah_diaudit ?? 0);
                            $totalBelumDiaudit = (int) ($aggRow->total_belum_diaudit ?? 0);
                            $totalBalancingGlobal = (int) ($aggRow->total_balancing ?? 0);
                            $baseSalesOnly = (float) ($aggRow->non_split_base_sales ?? 0);
                            $deductions = (float) ($aggRow->non_split_deductions ?? 0);

                            // Non-split payment method sums in SQL
                            $pmAggQuery = DB::table('stock_outs')
                                ->whereIn('stock_outs.category', $salesCategories)
                                ->whereRaw("NOT ({$isCancelSql}) AND ({$isBaseSaleSql} OR {$isTtSql} OR {$isBalancingSql}) AND {$noSplitSql}");
                            $applyLocalScope($pmAggQuery);
                            foreach ($pmAggQuery->selectRaw("stock_outs.payment_method_id, COALESCE(SUM({$priceSql}), 0) as total")->groupBy('stock_outs.payment_method_id')->get() as $pmRow) {
                                $mName = $pmRow->payment_method_id ? ($paymentMethods->get($pmRow->payment_method_id)?->name ?? 'Lainnya') : 'CASH TOKO';
                                $pSums[$mName] = ($pSums[$mName] ?? 0) + (float) $pmRow->total;
                            }

                            // Fetch ONLY rows needing split_payments or tukar_tambah/downgrade exchange lookup
                            $specialRawQuery = DB::table('stock_outs')
                                ->whereIn('stock_outs.category', $salesCategories)
                                ->whereRaw("NOT ({$isCancelSql}) AND (NOT ({$noSplitSql}) OR {$isTtSql} OR {$isDowngradeSql})")
                                ->select('stock_outs.id', 'payment_method_id', 'category', 'receipt_id', 'selling_price', 'paid_amount', 'split_payments', 'notes', 'sales_account');
                            $applyLocalScope($specialRawQuery);

                            $specialRawQuery->chunkById(5000, function ($rawChunk) use (
                                $paymentMethods,
                                &$pSums,
                                &$baseSalesOnly,
                                &$tradeSelisih,
                                &$deductions,
                                &$totalTradeOutgoing,
                                &$totalTradeIncoming,
                                &$totalDowngradeOutgoing,
                                &$totalDowngradeIncoming
                            ) {
                                $exchangeMaps = self::fetchExchangeMaps($rawChunk);
                                $ttMap = $exchangeMaps['tt'];
                                $dgMap = $exchangeMaps['dg'];

                                foreach ($rawChunk as $ps) {
                                    $notes = strtolower($ps->notes ?? '');
                                    $sa = strtolower($ps->sales_account ?? '');
                                    $cat = strtolower(str_replace(' ', '_', $ps->category ?? ''));
                                    $price = $cat === 'balancing' ? (float) ($ps->selling_price ?? 0) : (in_array($cat, ['dp', 'pelunasan_dp']) ? max(0, abs((float) ($ps->paid_amount ?? 0))) : max(0, abs((float) ($ps->selling_price ?? 0))));
                                    $cleanReceipt = strtolower(trim((string) ($ps->receipt_id ?? '')));

                                    $saleType = 'ignored';
                                    if ($cat === 'tukar_tambah') {
                                        $saleType = 'tukar_tambah';
                                    } elseif (in_array($cat, ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'pos', 'sale', 'bundling', 'brand_ambassador', 'event_/_sponsorship', 'event_sponsorship', 'dp', 'pelunasan_dp'])) {
                                        $saleType = 'base_sale';
                                    } elseif (str_contains($notes, 'barang angkat') || str_contains($notes, 'angkat barang') || str_contains($notes, 'angkat_barang') || str_contains($sa, 'barang angkat') || str_contains($sa, 'angkat barang') || str_contains($sa, 'angkat_barang') || $cat === 'angkat_barang') {
                                        $saleType = 'angkat_barang';
                                    } elseif ($cat === 'downgrade' || str_contains($notes, 'downgrade') || str_contains($sa, 'downgrade')) {
                                        $saleType = 'downgrade';
                                    } elseif ($cat === 'refund' || str_contains($notes, 'refund') || str_contains($sa, 'refund')) {
                                        $saleType = 'refund';
                                    } elseif ($cat === 'balancing') {
                                        $saleType = 'balancing';
                                    }

                                    $spTotal = 0;
                                    $hasSplit = false;
                                    if ($ps->split_payments) {
                                        $sData = is_string($ps->split_payments) ? json_decode($ps->split_payments, true) : $ps->split_payments;
                                        if (is_array($sData)) {
                                            $hasSplit = true;
                                            $remainingToAllocate = $price;
                                            foreach ($sData as $sp) {
                                                $amt = abs((float) ($sp['amount'] ?? 0));
                                                if ($saleType === 'balancing' && $price < 0) {
                                                    $amt = -$amt;
                                                }
                                                $spTotal += abs($amt);
                                                if ($saleType === 'base_sale' || $saleType === 'tukar_tambah' || $saleType === 'balancing') {
                                                    $pm = $paymentMethods->get($sp['payment_method_id'] ?? ($sp['method_id'] ?? null));
                                                    $mName = $pm?->name ?? 'Lainnya';
                                                    $allocatedAmt = min($amt, $remainingToAllocate);
                                                    $pSums[$mName] = ($pSums[$mName] ?? 0) + $allocatedAmt;
                                                    $remainingToAllocate -= $allocatedAmt;
                                                }
                                            }
                                        }
                                    }

                                    $effectivePrice = ($spTotal > 0 && $cat !== 'balancing') ? min($spTotal, $price) : $price;

                                    if ($hasSplit && ($saleType === 'base_sale' || $saleType === 'balancing')) {
                                        $baseSalesOnly += $effectivePrice;
                                    } elseif ($saleType === 'tukar_tambah') {
                                        $ttRec = $ttMap[$cleanReceipt] ?? null;
                                        $outPrice = floatval($ttRec->outgoing_price ?? 0);
                                        if ($outPrice <= 0) {
                                            $outPrice = $effectivePrice;
                                        }
                                        $inPrice = floatval($ttRec->incoming_cost_price ?? 0);
                                        $totalTradeOutgoing += $outPrice;
                                        $totalTradeIncoming += $inPrice;
                                        $tradeSelisih += $effectivePrice;
                                    } elseif ($saleType === 'downgrade') {
                                        $dgRec = $dgMap[$cleanReceipt] ?? null;
                                        $outDg = floatval($dgRec->outgoing_price ?? 0);
                                        $inDg = floatval($dgRec->incoming_cost_price ?? 0);
                                        if ($outDg > 0 || $inDg > 0) {
                                            $totalDowngradeOutgoing += $outDg;
                                            $totalDowngradeIncoming += $inDg;
                                        } else {
                                            $deductions += $effectivePrice;
                                        }
                                    } elseif ($hasSplit && ($saleType === 'refund' || $saleType === 'angkat_barang')) {
                                        $deductions += $effectivePrice;
                                    }
                                }
                            }, 'stock_outs.id', 'id');
                        } else {
                        $rawStatsQuery = DB::table('stock_outs');
                        $applyLocalScope($rawStatsQuery);
                        $rawStatsQuery->whereIn('stock_outs.category', $salesCategories)
                            ->select(
                                'stock_outs.id',
                                'payment_method_id',
                                'category',
                                'receipt_id',
                                'selling_price',
                                'paid_amount',
                                'total_discount',
                                'split_payments',
                                'notes',
                                'sales_account'
                            );

                        $rawStatsQuery->chunkById(5000, function ($rawChunk) use (
                            $paymentMethods,
                            &$pSums,
                            &$baseSalesOnly,
                            &$tradeSelisih,
                            &$deductions,
                            &$totalTradeOutgoing,
                            &$totalTradeIncoming,
                            &$totalDowngradeOutgoing,
                            &$totalDowngradeIncoming,
                            &$totalSudahDiaudit,
                            &$totalBelumDiaudit,
                            &$totalCancelGlobal,
                            &$totalBalancingGlobal,
                            &$totalTransaksi
                        ) {
                            $totalTransaksi += count($rawChunk);

                            $exchangeMaps = self::fetchExchangeMaps($rawChunk);
                            $ttMap = $exchangeMaps['tt'];
                            $dgMap = $exchangeMaps['dg'];

                            $auditedStockOutIds = [];
                            $chunkIds = $rawChunk->pluck('id')->filter()->unique()->values()->toArray();
                            if (!empty($chunkIds)) {
                                foreach (array_chunk($chunkIds, 1000) as $idChunk) {
                                    foreach (DB::table('audit_answers')->whereIn('stock_out_id', $idChunk)->distinct()->pluck('stock_out_id') as $aid) {
                                        $auditedStockOutIds[$aid] = true;
                                    }
                                }
                            }

                            foreach ($rawChunk as $ps) {
                                $notes = strtolower($ps->notes ?? '');
                                $sa = strtolower($ps->sales_account ?? '');
                                $cat = strtolower(str_replace(' ', '_', $ps->category ?? ''));
                                $price = $cat === 'balancing' ? (float) ($ps->selling_price ?? 0) : (in_array($cat, ['dp', 'pelunasan_dp']) ? max(0, abs((float) ($ps->paid_amount ?? 0))) : max(0, abs((float) ($ps->selling_price ?? 0))));
                                $cleanReceipt = strtolower(trim((string) ($ps->receipt_id ?? '')));

                                $saleType = 'ignored';
                                if ($cat === 'tukar_tambah') {
                                    $saleType = 'tukar_tambah';
                                } elseif (in_array($cat, ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'pos', 'sale', 'bundling', 'brand_ambassador', 'event_/_sponsorship', 'event_sponsorship', 'dp', 'pelunasan_dp'])) {
                                    $saleType = 'base_sale';
                                } elseif (str_contains($notes, 'barang angkat') || str_contains($notes, 'angkat barang') || str_contains($notes, 'angkat_barang') || str_contains($sa, 'barang angkat') || str_contains($sa, 'angkat barang') || str_contains($sa, 'angkat_barang') || $cat === 'angkat_barang') {
                                    $saleType = 'angkat_barang';
                                } elseif ($cat === 'downgrade' || str_contains($notes, 'downgrade') || str_contains($sa, 'downgrade')) {
                                    $saleType = 'downgrade';
                                } elseif ($cat === 'refund' || str_contains($notes, 'refund') || str_contains($sa, 'refund')) {
                                    $saleType = 'refund';
                                } elseif ($cat === 'balancing') {
                                    $saleType = 'balancing';
                                    $totalBalancingGlobal++;
                                }

                                if ($cat === 'cancel_penjualan') {
                                    $totalCancelGlobal++;
                                    continue;
                                } elseif (isset($auditedStockOutIds[$ps->id])) {
                                    $totalSudahDiaudit++;
                                } else {
                                    $totalBelumDiaudit++;
                                }

                                $spTotal = 0;
                                if ($ps->split_payments) {
                                    $sData = is_string($ps->split_payments) ? json_decode($ps->split_payments, true) : $ps->split_payments;
                                    if (is_array($sData)) {
                                        $remainingToAllocate = $price;
                                        foreach ($sData as $sp) {
                                            $amt = abs((float) ($sp['amount'] ?? 0));
                                            if ($saleType === 'balancing' && $price < 0) {
                                                $amt = -$amt;
                                            }
                                            $spTotal += abs($amt);
                                            if ($saleType === 'base_sale' || $saleType === 'tukar_tambah' || $saleType === 'balancing') {
                                                $pm = $paymentMethods->get($sp['payment_method_id'] ?? ($sp['method_id'] ?? null));
                                                $mName = $pm?->name ?? 'Lainnya';
                                                $allocatedAmt = min($amt, $remainingToAllocate);
                                                $pSums[$mName] = ($pSums[$mName] ?? 0) + $allocatedAmt;
                                                $remainingToAllocate -= $allocatedAmt;
                                            }
                                        }
                                    }
                                } else {
                                    if ($saleType === 'base_sale' || $saleType === 'tukar_tambah' || $saleType === 'balancing') {
                                        $mName = $ps->payment_method_id ? ($paymentMethods->get($ps->payment_method_id)?->name ?? 'Lainnya') : 'CASH TOKO';
                                        $pSums[$mName] = ($pSums[$mName] ?? 0) + $price;
                                    }
                                }

                                // USER RULE: Omset MUST strictly follow actual received payments (spTotal) over database selling_price!
                                // If spTotal exceeds price, it means there is kembalian (change), so we cap it to price.
                                $effectivePrice = ($spTotal > 0 && $cat !== 'balancing') ? min($spTotal, $price) : $price;

                                if ($saleType === 'base_sale' || $saleType === 'balancing') {
                                    $baseSalesOnly += $effectivePrice;
                                } elseif ($saleType === 'tukar_tambah') {
                                    $ttRec = $ttMap[$cleanReceipt] ?? null;
                                    $outPrice = floatval($ttRec->outgoing_price ?? 0);
                                    if ($outPrice <= 0) {
                                        $outPrice = $effectivePrice;
                                    }
                                    $inPrice = floatval($ttRec->incoming_cost_price ?? 0);

                                    $totalTradeOutgoing += $outPrice;
                                    $totalTradeIncoming += $inPrice;
                                    $tradeSelisih += $effectivePrice;
                                } elseif ($saleType === 'downgrade') {
                                    $dgRec = $dgMap[$cleanReceipt] ?? null;
                                    $outDg = floatval($dgRec->outgoing_price ?? 0);
                                    $inDg = floatval($dgRec->incoming_cost_price ?? 0);
                                    if ($outDg > 0 || $inDg > 0) {
                                        $totalDowngradeOutgoing += $outDg;
                                        $totalDowngradeIncoming += $inDg;
                                    } else {
                                        $deductions += $effectivePrice;
                                    }
                                } elseif ($saleType === 'refund' || $saleType === 'angkat_barang') {
                                    $deductions += $effectivePrice;
                                }
                            }
                        }, 'stock_outs.id', 'id');
                        }

                        $paymentTotal = $baseSalesOnly + $totalTradeOutgoing + $totalDowngradeOutgoing;
                        $omsetBersih = $paymentTotal - $totalTradeIncoming - $totalDowngradeIncoming - $deductions;
                        $__profEnd();

                        $map = ['apple_lux' => 0, 'hp' => 0, 'iphone' => 0, 'android' => 0, 'apply' => 0, 'arcis' => 0, 'debs' => 0, 'dokter_pstore' => 0, 'jaringan' => 0, 'sim_card' => 0, 'laptop' => 0, 'tv' => 0, 'accessories' => 0, 'inventaris_toko' => 0, 'pspatu' => 0, 'psshion' => 0, 'icloud' => 0, 'others' => 0];
                        $mapRp = ['apple_lux' => 0, 'hp' => 0, 'accessories' => 0, 'apply' => 0, 'arcis' => 0, 'debs' => 0, 'dokter_pstore' => 0, 'jaringan' => 0, 'sim_card' => 0, 'laptop' => 0, 'tv' => 0, 'inventaris_toko' => 0, 'pspatu' => 0, 'psshion' => 0, 'icloud' => 0, 'others' => 0];
                        $productTradeSelisih = 0;
                        $soldDetails = [];
                        $stockReport = ['apple_lux' => 0, 'hp' => 0, 'accessories' => 0, 'apply' => 0, 'arcis' => 0, 'debs' => 0, 'dokter_pstore' => 0, 'jaringan' => 0, 'sim_card' => 0, 'laptop' => 0, 'tv' => 0, 'inventaris_toko' => 0, 'pspatu' => 0, 'psshion' => 0, 'icloud' => 0, 'others' => 0];
                        $rawStockDetails = ['hp' => [], 'apple_lux' => [], 'accessories' => [], 'apply' => [], 'arcis' => [], 'debs' => [], 'dokter_pstore' => [], 'laptop' => [], 'tv' => [], 'jaringan' => [], 'sim_card' => [], 'inventaris_toko' => [], 'pspatu' => [], 'psshion' => [], 'icloud' => [], 'others' => []];

                        $getCategoryByItem = function ($did, $isHp = false, $name = '') {
                            $did = (int) $did;

                            $idMap = [
                                6 => 'apple_lux',      // Apple Luxury
                                7 => 'hp',              // Android New
                                8 => 'hp',              // Apple Merakyat
                                9 => 'hp',              // Android Second
                                10 => 'accessories',     // Pstore Accesories
                                11 => 'apply',           // Apply
                                13 => 'debs',            // Debs
                                14 => 'arcis',           // Arcis
                                15 => 'dokter_pstore',   // Dokter Pstore
                                16 => 'laptop',          // Laptopsss
                                17 => 'tv',              // tvstOre
                                18 => 'sim_card',        // Sim Card
                                19 => 'jaringan',        // network
                                20 => 'jasa',            // Jasa
                                21 => 'inventaris_toko',  // Inventaris Toko
                                22 => 'pspatu',          // pspatu
                                23 => 'psshion',         // psshion
                                24 => 'icloud',          // iCloud
                            ];

                            if (isset($idMap[$did])) {
                                return $idMap[$did];
                            }

                            $nameLower = strtolower($name ?? '');
                            if (str_contains($nameLower, 'icloud'))
                                return 'icloud';
                            if (str_contains($nameLower, 'jasa') || str_contains($nameLower, 'service') || str_contains($nameLower, 'servis'))
                                return 'jasa';
                            if (str_contains($nameLower, 'case') || str_contains($nameLower, 'charger') || str_contains($nameLower, 'kabel') || str_contains($nameLower, 'adaptor') || str_contains($nameLower, 'tempered'))
                                return 'accessories';

                            return $isHp ? 'hp' : 'others';
                        };

                        $addUnitToMap = function (&$map, $brand, $itemCategory, $trxCategory = null) {
                            $brand = strtolower($brand ?? '');
                            $trxCategory = strtolower($trxCategory ?? '');

                            // Only count towards HP totals if it's a standard sale, not a return/retrieval or special activity
                            $isStandardSale = !in_array($trxCategory, ['refund', 'angkat_barang', 'cancel_penjualan', 'tukar_unit']);

                            if ($isStandardSale) {
                                if ($itemCategory === 'apple_lux') {
                                    $map['apple_lux']++;
                                } elseif ($itemCategory === 'inventaris_toko') {
                                    if (!isset($map['inventaris_toko']))
                                        $map['inventaris_toko'] = 0;
                                    $map['inventaris_toko']++;
                                } else {
                                    if ($brand === 'apple' || str_contains($brand, 'iphone')) {
                                        $map['iphone']++;
                                    } else {
                                        // Count all other HP items as Android for summary purposes
                                        $map['android']++;
                                    }

                                    if (!isset($map[$itemCategory]))
                                        $map[$itemCategory] = 0;
                                    $map[$itemCategory]++;
                                }
                            }
                        };

                        // 1. HP transactions from stock_out_items
                        $hpItemsQuery = DB::table('stock_out_items')
                            ->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')
                            ->leftJoin('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')
                            ->leftJoin('products', 'product_details.product_id', '=', 'products.id')
                            ->whereIn('stock_outs.category', ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'tukar_unit', 'tukar_tambah', 'downgrade', 'cancel_penjualan', 'refund', 'angkat_barang', 'sale', 'pos', 'SALE', 'POS', 'Sale', 'Pos', 'PENJUALAN_STORE', 'Penjualan_Store', 'bundling', 'dp', 'pelunasan_dp']);
                        $applyLocalScope($hpItemsQuery);

                        $activityDetails = ['refund' => [], 'retur' => [], 'angkat_barang' => [], 'tukar_unit' => [], 'tukar_tambah' => [], 'downgrade' => [], 'in_tt' => [], 'in_dg' => [], 'out_dg' => []];

                        // Deduct discrepancy strictly from HP items
                        $receiptHpDiscounts = [];

                        $__profBegin('allHpSums+allNhpSums+trxQuery');
                        if ($isLite) {
                            $stdCats = ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'sale', 'pos', 'bundling', 'dp', 'pelunasan_dp'];
                            $hpReceiptTotals = DB::table('stock_out_items')
                                ->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')
                                ->whereIn('stock_outs.category', $stdCats)
                                ->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                ->whereNull('stock_outs.deleted_at');
                            $applyLocalScope($hpReceiptTotals);
                            $hpReceiptTotals->groupBy('stock_outs.receipt_id')
                                ->select('stock_outs.receipt_id', DB::raw('SUM(stock_out_items.selling_price - COALESCE(stock_out_items.item_discount, 0)) as hp_total'));

                            $nhpReceiptTotals = DB::table('stock_out_non_hp_items')
                                ->join('stock_outs', 'stock_out_non_hp_items.stock_out_id', '=', 'stock_outs.id')
                                ->whereIn('stock_outs.category', $stdCats)
                                ->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                ->whereNull('stock_outs.deleted_at');
                            $applyLocalScope($nhpReceiptTotals);
                            $nhpReceiptTotals->groupBy('stock_outs.receipt_id')
                                ->select('stock_outs.receipt_id', DB::raw('SUM((stock_out_non_hp_items.selling_price - COALESCE(stock_out_non_hp_items.item_discount, 0)) * stock_out_non_hp_items.quantity) as nhp_total'));

                            $trxBase = DB::table('stock_outs')
                                ->whereIn('stock_outs.category', $stdCats)
                                ->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                                ->whereNull('stock_outs.deleted_at')
                                ->select('stock_outs.receipt_id', 'stock_outs.selling_price', 'stock_outs.paid_amount', 'stock_outs.category', 'stock_outs.split_payments');
                            $applyLocalScope($trxBase);

                            $discRows = DB::query()
                                ->fromSub($trxBase, 't')
                                ->leftJoinSub($hpReceiptTotals, 'h', 'h.receipt_id', '=', 't.receipt_id')
                                ->leftJoinSub($nhpReceiptTotals, 'n', 'n.receipt_id', '=', 't.receipt_id')
                                ->select(
                                    't.receipt_id',
                                    't.selling_price',
                                    't.paid_amount',
                                    't.category',
                                    't.split_payments',
                                    DB::raw('COALESCE(h.hp_total, 0) as hp_total'),
                                    DB::raw('COALESCE(h.hp_total, 0) + COALESCE(n.nhp_total, 0) as sum_items')
                                )
                                ->whereRaw("(
                                    (COALESCE(h.hp_total, 0) + COALESCE(n.nhp_total, 0) = 0 AND LOWER(t.category) IN ('dp', 'pelunasan_dp'))
                                    OR (COALESCE(h.hp_total, 0) + COALESCE(n.nhp_total, 0) > 0 AND ABS((COALESCE(h.hp_total, 0) + COALESCE(n.nhp_total, 0)) - (CASE WHEN LOWER(t.category) IN ('dp', 'pelunasan_dp') THEN ABS(COALESCE(t.paid_amount, 0)) ELSE ABS(COALESCE(t.selling_price, 0)) END)) > 0.01)
                                    OR t.split_payments IS NOT NULL
                                )")
                                ->cursor();

                            foreach ($discRows as $trx) {
                                if (!in_array(strtolower($trx->category), ['refund', 'angkat_barang', 'cancel_penjualan', 'tukar_unit', 'tukar_tambah'])) {
                                    $sumItems = (float) $trx->sum_items;
                                    $price = (strtolower($trx->category) === 'pelunasan_dp' || strtolower($trx->category) === 'dp')
                                        ? max(0, abs((float) ($trx->paid_amount ?? 0)))
                                        : max(0, abs((float) ($trx->selling_price ?? 0)));

                                    $spTotal = 0;
                                    if ($trx->split_payments) {
                                        $sData = is_string($trx->split_payments) ? json_decode($trx->split_payments, true) : $trx->split_payments;
                                        if (is_array($sData)) {
                                            foreach ($sData as $sp) {
                                                $spTotal += abs((float) ($sp['amount'] ?? 0));
                                            }
                                        }
                                    }
                                    $targetOmset = ($spTotal > 0) ? min($spTotal, $price) : $price;

                                    if ($sumItems == 0 && in_array(strtolower($trx->category), ['dp', 'pelunasan_dp'])) {
                                        $mapRp['hp'] = ($mapRp['hp'] ?? 0) + $targetOmset;
                                    }

                                    if ($sumItems > 0 && $targetOmset > 0 && abs($sumItems - $targetOmset) > 0.01) {
                                        $receiptHpDiscounts[$trx->receipt_id] = $sumItems - $targetOmset;
                                        $hpSumsByReceipt[$trx->receipt_id] = (float) $trx->hp_total;
                                    }
                                }
                            }
                        } else {
                        $allHpSums = DB::table('stock_out_items')
                            ->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')
                            ->whereIn('stock_outs.category', ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'sale', 'pos', 'bundling', 'dp', 'pelunasan_dp'])
                            ->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                            ->whereNull('stock_outs.deleted_at')
                            ->groupBy('stock_outs.receipt_id')
                            ->select('stock_outs.receipt_id', DB::raw('SUM(stock_out_items.selling_price - COALESCE(stock_out_items.item_discount, 0)) as total'));
                        $applyLocalScope($allHpSums);

                        $allNhpSums = DB::table('stock_out_non_hp_items')
                            ->join('stock_outs', 'stock_out_non_hp_items.stock_out_id', '=', 'stock_outs.id')
                            ->whereIn('stock_outs.category', ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'sale', 'pos', 'bundling', 'dp', 'pelunasan_dp'])
                            ->whereBetween('stock_outs.reporting_date', [$startDate, $endDate])
                            ->whereNull('stock_outs.deleted_at')
                            ->groupBy('stock_outs.receipt_id')
                            ->select('stock_outs.receipt_id', DB::raw('SUM((stock_out_non_hp_items.selling_price - COALESCE(stock_out_non_hp_items.item_discount, 0)) * stock_out_non_hp_items.quantity) as total'));
                        $applyLocalScope($allNhpSums);

                        $itemSumsByReceipt = [];
                        foreach ($allHpSums->cursor() as $r) {
                            $hpSumsByReceipt[$r->receipt_id] = (float) $r->total;
                            $itemSumsByReceipt[$r->receipt_id] = (float) $r->total;
                        }
                        foreach ($allNhpSums->cursor() as $r) {
                            $itemSumsByReceipt[$r->receipt_id] = ($itemSumsByReceipt[$r->receipt_id] ?? 0) + (float) $r->total;
                        }
                        $trxQuery = DB::table('stock_outs')
                            ->whereIn('category', ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'sale', 'pos', 'bundling', 'dp', 'pelunasan_dp'])
                            ->whereBetween('reporting_date', [$startDate, $endDate])
                            ->whereNull('deleted_at')
                            ->select('stock_outs.id', 'receipt_id', 'selling_price', 'paid_amount', 'category', 'split_payments');
                        $applyLocalScope($trxQuery);

                        $trxQuery->chunkById(5000, function ($trxChunk) use ($itemSumsByReceipt, &$mapRp, &$receiptHpDiscounts) {
                            foreach ($trxChunk as $trx) {
                                if (!in_array(strtolower($trx->category), ['refund', 'angkat_barang', 'cancel_penjualan', 'tukar_unit', 'tukar_tambah'])) {
                                    $sumItems = $itemSumsByReceipt[$trx->receipt_id] ?? 0;

                                    $price = (strtolower($trx->category) === 'pelunasan_dp' || strtolower($trx->category) === 'dp')
                                        ? max(0, abs((float) ($trx->paid_amount ?? 0)))
                                        : max(0, abs((float) ($trx->selling_price ?? 0)));

                                    $spTotal = 0;
                                    if ($trx->split_payments) {
                                        $sData = is_string($trx->split_payments) ? json_decode($trx->split_payments, true) : $trx->split_payments;
                                        if (is_array($sData)) {
                                            foreach ($sData as $sp) {
                                                $spTotal += abs((float) ($sp['amount'] ?? 0));
                                            }
                                        }
                                    }
                                    $targetOmset = ($spTotal > 0) ? min($spTotal, $price) : $price;

                                    // If this is a DP transaction with no items attached, add its omset directly to HP Sales
                                    if ($sumItems == 0 && in_array(strtolower($trx->category), ['dp', 'pelunasan_dp'])) {
                                        $mapRp['hp'] = ($mapRp['hp'] ?? 0) + $targetOmset;
                                    }

                                    if ($sumItems > 0 && $targetOmset > 0 && abs($sumItems - $targetOmset) > 0.01) {
                                        $discrepancy = $sumItems - $targetOmset;
                                        $receiptHpDiscounts[$trx->receipt_id] = $discrepancy;
                                    }
                                }
                            }
                        }, 'stock_outs.id', 'id');
                        }
                        $__profEnd();

                        $__profBegin('hpItems');
                        $totalHpItems = 0;
                        $activityCountsLite = ['refund' => 0, 'retur' => 0, 'angkat_barang' => 0, 'tukar_unit' => 0, 'tukar_tambah' => 0, 'downgrade' => 0, 'in_tt' => 0, 'in_dg' => 0, 'out_dg' => 0];
                        if ($isLite) {
                            $hpGrouped = $hpItemsQuery
                                ->select(
                                    'products.name',
                                    'products.brand',
                                    'product_details.distributor_id',
                                    'stock_outs.category',
                                    'stock_outs.notes',
                                    'stock_outs.sales_account',
                                    DB::raw('COUNT(*) as unit_count'),
                                    DB::raw('COALESCE(SUM(stock_out_items.selling_price - COALESCE(stock_out_items.item_discount, 0)), 0) as sum_net_price'),
                                    DB::raw('COALESCE(SUM(ABS(COALESCE(stock_outs.selling_price, 0))), 0) as sum_abs_total_diff')
                                )
                                ->groupBy(
                                    'products.name',
                                    'products.brand',
                                    'product_details.distributor_id',
                                    'stock_outs.category',
                                    'stock_outs.notes',
                                    'stock_outs.sales_account'
                                )
                                ->cursor();

                            foreach ($hpGrouped as $hp) {
                                $cnt = (int) $hp->unit_count;
                                $totalHpItems += $cnt;
                                $catLower = $resolveActualCategory($hp->category, $hp->notes, $hp->sales_account);
                                if (in_array($catLower, ['refund', 'retur', 'angkat_barang', 'tukar_unit', 'tukar_tambah', 'downgrade'])) {
                                    $key = $catLower === 'downgrade' ? 'out_dg' : $catLower;
                                    $activityCountsLite[$key] += $cnt;
                                }

                                $isStandardSale = !in_array($catLower, ['refund', 'angkat_barang', 'cancel_penjualan', 'tukar_unit']);
                                $itemCat = $getCategoryByItem($hp->distributor_id, true, $hp->name);
                                for ($u = 0; $u < $cnt; $u++) {
                                    $addUnitToMap($map, $hp->brand, $itemCat, $catLower);
                                }

                                if ($isStandardSale || $catLower === 'tukar_tambah') {
                                    if ($catLower === 'tukar_tambah') {
                                        $productTradeSelisih += (float) $hp->sum_abs_total_diff;
                                    }
                                    if (!isset($mapRp[$itemCat])) {
                                        $mapRp[$itemCat] = 0;
                                    }
                                    $mapRp[$itemCat] += (float) $hp->sum_net_price;
                                }
                            }

                            if (!empty($receiptHpDiscounts)) {
                                foreach (array_chunk(array_keys($receiptHpDiscounts), 500) as $rChunk) {
                                    $discItems = DB::table('stock_out_items')
                                        ->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')
                                        ->leftJoin('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')
                                        ->leftJoin('products', 'product_details.product_id', '=', 'products.id')
                                        ->whereIn('stock_outs.receipt_id', $rChunk)
                                        ->whereNull('stock_outs.deleted_at')
                                        ->select('products.name', 'product_details.distributor_id', 'stock_out_items.selling_price as item_price', 'stock_out_items.item_discount', 'stock_outs.category', 'stock_outs.notes', 'stock_outs.sales_account', 'stock_outs.receipt_id')
                                        ->get();
                                    foreach ($discItems as $di) {
                                        $catLower = $resolveActualCategory($di->category, $di->notes, $di->sales_account);
                                        $isStandardSale = !in_array($catLower, ['refund', 'angkat_barang', 'cancel_penjualan', 'tukar_unit']);
                                        if ($isStandardSale && $catLower !== 'tukar_tambah') {
                                            $receiptId = $di->receipt_id ?? 'unknown';
                                            if (isset($receiptHpDiscounts[$receiptId])) {
                                                $disc = $receiptHpDiscounts[$receiptId];
                                                $hpTotal = $hpSumsByReceipt[$receiptId] ?? 0;
                                                if ($hpTotal > 0) {
                                                    $price = (float) $di->item_price - (float) ($di->item_discount ?? 0);
                                                    $itemCat = $getCategoryByItem($di->distributor_id, true, $di->name);
                                                    $mapRp[$itemCat] = ($mapRp[$itemCat] ?? 0) - (($price / $hpTotal) * $disc);
                                                }
                                            }
                                        }
                                    }
                                }
                            }
                        } else {
                        foreach ($hpItemsQuery->select('products.name', 'products.brand', 'product_details.distributor_id', 'product_details.storage', 'product_details.cost_price', 'stock_out_items.selling_price as item_price', 'stock_out_items.item_discount', 'stock_outs.category', 'product_details.imei', 'stock_outs.selling_price as total_diff', 'stock_outs.notes', 'stock_outs.sales_account', 'stock_outs.paid_amount', 'stock_outs.selling_price as trx_selling_price', 'stock_outs.receipt_id', 'stock_outs.total_discount')->cursor() as $hp) {
                            $totalHpItems++;
                            $catLower = $resolveActualCategory($hp->category, $hp->notes, $hp->sales_account);
                            if (in_array($catLower, ['refund', 'retur', 'angkat_barang', 'tukar_unit', 'tukar_tambah', 'downgrade'])) {
                                $key = $catLower === 'downgrade' ? 'out_dg' : $catLower;
                                $activityDetails[$key][] = [
                                    'name' => $hp->name,
                                    'imei' => $hp->imei,
                                    'storage' => $hp->storage,
                                    'price' => in_array($catLower, ['tukar_tambah'])
                                        ? abs((float) $hp->total_diff)
                                        : (float) ($hp->item_price > 0 ? $hp->item_price : ($hp->cost_price ?? 0))
                                ];
                            }

                            // Standard sales criteria: Exclude refunds from standard unit/revenue maps
                            $isStandardSale = !in_array($catLower, ['refund', 'angkat_barang', 'cancel_penjualan', 'tukar_unit']);

                            $itemCat = $getCategoryByItem($hp->distributor_id, true, $hp->name);
                            $addUnitToMap($map, $hp->brand, $itemCat, $catLower);

                            if ($isStandardSale || $catLower === 'tukar_tambah') {
                                // Omset is based on the outgoing item price for ALL sales (Base, TT Out, Downgrade Out)
                                $price = (float) $hp->item_price - (float) ($hp->item_discount ?? 0);

                                if ($isStandardSale && $catLower !== 'tukar_tambah') {
                                    $receiptId = $hp->receipt_id ?? 'unknown';
                                    if (isset($receiptHpDiscounts[$receiptId])) {
                                        $disc = $receiptHpDiscounts[$receiptId];
                                        $hpTotal = $hpSumsByReceipt[$receiptId] ?? 0;
                                        if ($hpTotal > 0) {
                                            // Deduct proportionally across HP items in this receipt
                                            $price -= ($price / $hpTotal) * $disc;
                                        }
                                    }
                                }

                                if ($catLower === 'tukar_tambah') {
                                    $productTradeSelisih += abs((float) $hp->total_diff);
                                }

                                if (!isset($mapRp[$itemCat]))
                                    $mapRp[$itemCat] = 0;
                                $mapRp[$itemCat] += $price;
                                $soldDetails[$itemCat][$hp->name ?? 'Unknown item'] = ($soldDetails[$itemCat][$hp->name ?? 'Unknown item'] ?? 0) + 1;
                            }
                        }

                        // 1b. Fetch ALL Incoming Trade-In Units (In TT) explicitly for report activity breakdown
                        }
                        $__profEnd();
                        $__profBegin('ttIncoming+dgIncoming');
                        if ($isLite) {
                            $ttBase = DB::table('tukar_tambahs')
                                ->join('stock_outs', function ($join) {
                                    $join->on(DB::raw('LOWER(TRIM(tukar_tambahs.receipt_id))'), '=', DB::raw('LOWER(TRIM(stock_outs.receipt_id))'));
                                })
                                ->whereNull('stock_outs.deleted_at')
                                ->where('stock_outs.category', '!=', 'cancel_penjualan');
                            $applyLocalScope($ttBase);

                            $emptyTtSql = "(tukar_tambahs.incoming_items IS NULL OR tukar_tambahs.incoming_items::text = '' OR tukar_tambahs.incoming_items::text = '[]' OR tukar_tambahs.incoming_items::text = 'null')";
                            $activityCountsLite['in_tt'] += (int) (clone $ttBase)->whereRaw($emptyTtSql)->count();

                            foreach ((clone $ttBase)->whereRaw("NOT ({$emptyTtSql})")->select('tukar_tambahs.incoming_items')->cursor() as $itt) {
                                $inItemsRaw = is_string($itt->incoming_items) ? json_decode($itt->incoming_items, true) : $itt->incoming_items;
                                if (is_array($inItemsRaw) && count($inItemsRaw) > 0) {
                                    foreach ($inItemsRaw as $inItem) {
                                        $imeis = $inItem['imeis'] ?? [];
                                        $activityCountsLite['in_tt'] += max(1, is_array($imeis) ? count($imeis) : 0);
                                    }
                                } else {
                                    $activityCountsLite['in_tt']++;
                                }
                            }

                            $dgBase = DB::table('downgrades')
                                ->join('stock_outs', function ($join) {
                                    $join->on(DB::raw('LOWER(TRIM(downgrades.receipt_id))'), '=', DB::raw('LOWER(TRIM(stock_outs.receipt_id))'));
                                })
                                ->whereNull('stock_outs.deleted_at')
                                ->where('stock_outs.category', '!=', 'cancel_penjualan');
                            $applyLocalScope($dgBase);
                            $dgCount = (int) $dgBase->count();
                            $activityCountsLite['downgrade'] += $dgCount;
                            $activityCountsLite['in_dg'] += $dgCount;
                        } else {
                        $ttIncomingQuery = DB::table('tukar_tambahs')
                            ->join('stock_outs', function ($join) {
                                $join->on(DB::raw('LOWER(TRIM(tukar_tambahs.receipt_id))'), '=', DB::raw('LOWER(TRIM(stock_outs.receipt_id))'));
                            })
                            ->leftJoin('product_types', 'tukar_tambahs.incoming_product_type_id', '=', 'product_types.id')
                            ->whereNull('stock_outs.deleted_at')
                            ->where('stock_outs.category', '!=', 'cancel_penjualan');

                        $applyLocalScope($ttIncomingQuery);

                        foreach (
                            $ttIncomingQuery->select(
                                'product_types.name as incoming_name',
                                'tukar_tambahs.incoming_cost_price',
                                'tukar_tambahs.incoming_imei',
                                'tukar_tambahs.incoming_storage',
                                'tukar_tambahs.incoming_items'
                            )->cursor() as $itt
                        ) {
                            $hasMulti = false;
                            if (!empty($itt->incoming_items)) {
                                $inItemsRaw = is_string($itt->incoming_items) ? json_decode($itt->incoming_items, true) : $itt->incoming_items;
                                if (is_array($inItemsRaw) && count($inItemsRaw) > 0) {
                                    $hasMulti = true;
                                    foreach ($inItemsRaw as $inItem) {
                                        $inProdType = $productTypes->get($inItem['product_type_id'] ?? 0);
                                        $imeis = $inItem['imeis'] ?? [];
                                        if (empty($imeis))
                                            $imeis = ['-'];
                                        foreach ($imeis as $imeiStr) {
                                            $activityDetails['in_tt'][] = [
                                                'name' => 'IN: ' . ($inProdType->name ?? 'Unit Masuk'),
                                                'imei' => $imeiStr,
                                                'storage' => $inItem['storage'] ?? '-',
                                                'price' => (float) ($inItem['buy_price'] ?? 0)
                                            ];
                                        }
                                    }
                                }
                            }

                            if (!$hasMulti) {
                                $activityDetails['in_tt'][] = [
                                    'name' => 'IN: ' . ($itt->incoming_name ?? 'Unit Masuk'),
                                    'imei' => $itt->incoming_imei ?? '-',
                                    'storage' => $itt->incoming_storage ?? '-',
                                    'price' => (float) $itt->incoming_cost_price
                                ];
                            }
                        }

                        // 1c. Fetch ALL Incoming Downgrade Units explicitly for report activity breakdown
                        $dgIncomingQuery = DB::table('downgrades')
                            ->join('stock_outs', function ($join) {
                                $join->on(DB::raw('LOWER(TRIM(downgrades.receipt_id))'), '=', DB::raw('LOWER(TRIM(stock_outs.receipt_id))'));
                            })
                            ->leftJoin('product_types', 'downgrades.incoming_product_type_id', '=', 'product_types.id')
                            ->whereNull('stock_outs.deleted_at')
                            ->where('stock_outs.category', '!=', 'cancel_penjualan');

                        $applyLocalScope($dgIncomingQuery);

                        foreach (
                            $dgIncomingQuery->select(
                                'product_types.name as incoming_name',
                                'downgrades.incoming_cost_price',
                                'downgrades.incoming_imei',
                                'downgrades.incoming_storage',
                                'stock_outs.selling_price'
                            )->cursor() as $idg
                        ) {
                            $activityDetails['downgrade'][] = [
                                'name' => 'IN: ' . ($idg->incoming_name ?? 'Unit Downgrade'),
                                'imei' => $idg->incoming_imei ?? '-',
                                'storage' => $idg->incoming_storage ?? '-',
                                // Use absolute net difference for Downgrade deduction to keep omset_bersih synced
                                'price' => abs((float) $idg->selling_price)
                            ];
                            $activityDetails['in_dg'][] = [
                                'name' => 'IN: ' . ($idg->incoming_name ?? 'Unit Downgrade'),
                                'imei' => $idg->incoming_imei ?? '-',
                                'storage' => $idg->incoming_storage ?? '-',
                                'price' => (float) $idg->incoming_cost_price
                            ];
                        }

                        // 2. Non-IMEI transactions (SQL GROUP BY for lite=1, cursor() for non-lite)
                        }
                        $__profEnd();
                        $__profBegin('nhpQuery+inventory_logs');
                        if ($isLite) {
                            $nhpGroupedQuery = DB::table('stock_out_non_hp_items')
                                ->join('stock_outs', 'stock_out_non_hp_items.stock_out_id', '=', 'stock_outs.id')
                                ->leftJoin('products', 'stock_out_non_hp_items.product_id', '=', 'products.id')
                                ->whereIn('stock_outs.category', $salesCategories)
                                ->select(
                                    'stock_out_non_hp_items.product_id',
                                    'stock_out_non_hp_items.distributor_id',
                                    'products.name as product_name',
                                    'products.brand as product_brand',
                                    'stock_outs.category as trx_category',
                                    'stock_outs.notes as trx_notes',
                                    'stock_outs.sales_account as trx_sales_account',
                                    'stock_outs.branch_id as trx_branch_id',
                                    'stock_outs.warehouse_id as trx_warehouse_id',
                                    'stock_outs.online_shop_id as trx_online_shop_id',
                                    DB::raw('COUNT(*) as row_count'),
                                    DB::raw('COALESCE(SUM(stock_out_non_hp_items.quantity), 0) as total_qty'),
                                    DB::raw('COALESCE(SUM((stock_out_non_hp_items.selling_price - COALESCE(stock_out_non_hp_items.item_discount, 0)) * stock_out_non_hp_items.quantity), 0) as total_net_price'),
                                    DB::raw('COALESCE(SUM(ABS(COALESCE(stock_out_non_hp_items.selling_price, 0)) * stock_out_non_hp_items.quantity), 0) as total_abs_price')
                                )
                                ->groupBy(
                                    'stock_out_non_hp_items.product_id',
                                    'stock_out_non_hp_items.distributor_id',
                                    'products.name',
                                    'products.brand',
                                    'stock_outs.category',
                                    'stock_outs.notes',
                                    'stock_outs.sales_account',
                                    'stock_outs.branch_id',
                                    'stock_outs.warehouse_id',
                                    'stock_outs.online_shop_id'
                                );
                            $applyLocalScope($nhpGroupedQuery);

                            $totalNhpItems = 0;
                            $nhpLogMemo = [];
                            $pendingLogKeys = [];
                            $pendingNhpGroups = [];

                            $applyNhpGroupStats = function (
                                $did,
                                string $catLower,
                                int $qty,
                                string $productName,
                                string $productBrand,
                                float $totalNetPrice,
                                float $totalAbsPrice
                            ) use (
                                $getCategoryByItem,
                                &$map,
                                &$mapRp,
                                &$productTradeSelisih
                            ) {
                                $cat = $getCategoryByItem($did, false, $productName);
                                $isStandardSale = !in_array($catLower, ['refund', 'angkat_barang', 'cancel_penjualan', 'downgrade', 'tukar_unit']);

                                if ($isStandardSale || $catLower === 'tukar_tambah') {
                                    if ($cat === 'apple_lux') {
                                        $map['apple_lux'] += $qty;
                                    } elseif ($cat === 'hp') {
                                        $brand = strtolower($productBrand);
                                        if ($brand === 'apple' || str_contains($brand, 'iphone'))
                                            $map['iphone'] += $qty;
                                        else
                                            $map['android'] += $qty;

                                        if (!isset($map['hp']))
                                            $map['hp'] = 0;
                                        $map['hp'] += $qty;
                                    } else {
                                        if (!isset($map[$cat]))
                                            $map[$cat] = 0;
                                        $map[$cat] += $qty;
                                    }

                                    if (!isset($mapRp[$cat]))
                                        $mapRp[$cat] = 0;

                                    if ($catLower === 'tukar_tambah') {
                                        $productTradeSelisih += $totalAbsPrice;
                                        $mapRp[$cat] += $totalAbsPrice;
                                    } else {
                                        $mapRp[$cat] += $totalNetPrice;
                                    }
                                }
                            };

                            foreach ($nhpGroupedQuery->cursor() as $item) {
                                $catLower = $resolveActualCategory($item->trx_category, $item->trx_notes, $item->trx_sales_account);

                                if (in_array($catLower, ['refund', 'retur', 'angkat_barang', 'tukar_unit', 'tukar_tambah', 'downgrade'])) {
                                    $key = $catLower === 'downgrade' ? 'out_dg' : $catLower;
                                    $activityCountsLite[$key] += (int) $item->row_count;
                                }

                                $qty = (int) $item->total_qty;
                                $totalNhpItems += $qty;
                                $did = $item->distributor_id;

                                if ($did) {
                                    $applyNhpGroupStats(
                                        $did,
                                        $catLower,
                                        $qty,
                                        (string) ($item->product_name ?? ''),
                                        (string) ($item->product_brand ?? ''),
                                        (float) ($item->total_net_price ?? 0),
                                        (float) ($item->total_abs_price ?? 0)
                                    );
                                } else {
                                    $lType = $item->trx_branch_id ? 'b' : ($item->trx_warehouse_id ? 'w' : ($item->trx_online_shop_id ? 'o' : 'n'));
                                    $lId = $item->trx_branch_id ?: ($item->trx_warehouse_id ?: ($item->trx_online_shop_id ?: 0));
                                    $cKey = "{$item->product_id}_{$lType}_{$lId}";

                                    if (!isset($pendingLogKeys[$cKey])) {
                                        $pendingLogKeys[$cKey] = [
                                            'product_id' => $item->product_id,
                                            'branch_id' => $item->trx_branch_id,
                                            'warehouse_id' => $item->trx_warehouse_id,
                                            'online_shop_id' => $item->trx_online_shop_id,
                                        ];
                                    }

                                    $pendingNhpGroups[] = [
                                        'cKey' => $cKey,
                                        'catLower' => $catLower,
                                        'qty' => $qty,
                                        'product_name' => (string) ($item->product_name ?? ''),
                                        'product_brand' => (string) ($item->product_brand ?? ''),
                                        'total_net_price' => (float) ($item->total_net_price ?? 0),
                                        'total_abs_price' => (float) ($item->total_abs_price ?? 0),
                                    ];
                                }
                            }

                            $pendingByLoc = ['branch' => [], 'warehouse' => [], 'online_shop' => [], 'none' => []];
                            foreach ($pendingLogKeys as $cKey => $meta) {
                                if (array_key_exists($cKey, $nhpLogMemo)) {
                                    continue;
                                }
                                $nhpLogMemo[$cKey] = null;
                                if ($meta['branch_id']) {
                                    $pendingByLoc['branch'][$cKey] = $meta;
                                } elseif ($meta['warehouse_id']) {
                                    $pendingByLoc['warehouse'][$cKey] = $meta;
                                } elseif ($meta['online_shop_id']) {
                                    $pendingByLoc['online_shop'][$cKey] = $meta;
                                } else {
                                    $pendingByLoc['none'][$cKey] = $meta;
                                }
                            }

                            foreach (['branch' => 'branch_id', 'warehouse' => 'warehouse_id', 'online_shop' => 'online_shop_id'] as $locType => $locCol) {
                                if (empty($pendingByLoc[$locType])) {
                                    continue;
                                }
                                foreach (array_chunk($pendingByLoc[$locType], 500, true) as $chunk) {
                                    $placeholders = [];
                                    $bindings = [];
                                    $keyByPair = [];
                                    foreach ($chunk as $cKey => $meta) {
                                        $placeholders[] = '(?, ?)';
                                        $bindings[] = (int) $meta['product_id'];
                                        $bindings[] = (int) $meta[$locCol];
                                        $keyByPair[$meta['product_id'] . '_' . $meta[$locCol]] = $cKey;
                                    }
                                    $inSql = implode(', ', $placeholders);
                                    $rows = DB::select(
                                        "SELECT DISTINCT ON (product_id, {$locCol}) product_id, {$locCol}, distributor_id
                                         FROM inventory_logs
                                         WHERE type = 'in' AND (product_id, {$locCol}) IN ({$inSql})
                                         ORDER BY product_id, {$locCol}, created_at DESC, id DESC",
                                        $bindings
                                    );
                                    foreach ($rows as $row) {
                                        $pairKey = $row->product_id . '_' . $row->{$locCol};
                                        if (isset($keyByPair[$pairKey])) {
                                            $nhpLogMemo[$keyByPair[$pairKey]] = $row->distributor_id ?? null;
                                        }
                                    }
                                }
                            }

                            if (!empty($pendingByLoc['none'])) {
                                foreach (array_chunk($pendingByLoc['none'], 500, true) as $chunk) {
                                    $productIds = array_values(array_unique(array_map(fn($m) => (int) $m['product_id'], $chunk)));
                                    $keyByProd = [];
                                    foreach ($chunk as $cKey => $meta) {
                                        $keyByProd[(int) $meta['product_id']] = $cKey;
                                    }
                                    $placeholders = implode(', ', array_fill(0, count($productIds), '?'));
                                    $rows = DB::select(
                                        "SELECT DISTINCT ON (product_id) product_id, distributor_id
                                         FROM inventory_logs
                                         WHERE type = 'in' AND product_id IN ({$placeholders})
                                         ORDER BY product_id, created_at DESC, id DESC",
                                        $productIds
                                    );
                                    foreach ($rows as $row) {
                                        $pid = (int) $row->product_id;
                                        if (isset($keyByProd[$pid])) {
                                            $nhpLogMemo[$keyByProd[$pid]] = $row->distributor_id ?? null;
                                        }
                                    }
                                }
                            }

                            foreach ($pendingNhpGroups as $pItem) {
                                $applyNhpGroupStats(
                                    $nhpLogMemo[$pItem['cKey']] ?? null,
                                    $pItem['catLower'],
                                    $pItem['qty'],
                                    $pItem['product_name'],
                                    $pItem['product_brand'],
                                    $pItem['total_net_price'],
                                    $pItem['total_abs_price']
                                );
                            }
                            unset($pendingLogKeys, $pendingNhpGroups);
                        } else {
                        $nhpQuery = DB::table('stock_out_non_hp_items')
                            ->join('stock_outs', 'stock_out_non_hp_items.stock_out_id', '=', 'stock_outs.id')
                            ->leftJoin('products', 'stock_out_non_hp_items.product_id', '=', 'products.id')
                            ->whereIn('stock_outs.category', $salesCategories)
                            ->select(
                                'stock_out_non_hp_items.id as nhp_id',
                                'stock_out_non_hp_items.product_id',
                                'stock_out_non_hp_items.distributor_id',
                                'stock_out_non_hp_items.quantity',
                                'stock_out_non_hp_items.selling_price',
                                'stock_out_non_hp_items.item_discount',
                                'products.name as product_name',
                                'products.brand as product_brand',
                                'stock_outs.category as trx_category',
                                'stock_outs.notes as trx_notes',
                                'stock_outs.sales_account as trx_sales_account',
                                'stock_outs.branch_id as trx_branch_id',
                                'stock_outs.warehouse_id as trx_warehouse_id',
                                'stock_outs.online_shop_id as trx_online_shop_id'
                            );
                        $applyLocalScope($nhpQuery);

                        $totalNhpItems = 0;
                        $nhpLogMemo = [];
                        $pendingLogKeys = [];
                        $pendingNhpItems = [];

                        $applyNhpStats = function (
                            $did,
                            string $catLower,
                            int $qty,
                            string $productName,
                            string $productBrand,
                            float $sellingPrice,
                            float $itemDiscount
                        ) use (
                            $getCategoryByItem,
                            &$map,
                            &$mapRp,
                            &$productTradeSelisih,
                            &$soldDetails
                        ) {
                            $cat = $getCategoryByItem($did, false, $productName);
                            $isStandardSale = !in_array($catLower, ['refund', 'angkat_barang', 'cancel_penjualan', 'downgrade', 'tukar_unit']);

                            if ($isStandardSale || $catLower === 'tukar_tambah') {
                                if ($cat === 'apple_lux') {
                                    $map['apple_lux'] += $qty;
                                } elseif ($cat === 'hp') {
                                    $brand = strtolower($productBrand);
                                    if ($brand === 'apple' || str_contains($brand, 'iphone'))
                                        $map['iphone'] += $qty;
                                    else
                                        $map['android'] += $qty;

                                    if (!isset($map['hp']))
                                        $map['hp'] = 0;
                                    $map['hp'] += $qty;
                                } else {
                                    if (!isset($map[$cat]))
                                        $map[$cat] = 0;
                                    $map[$cat] += $qty;
                                }

                                if (!isset($mapRp[$cat]))
                                    $mapRp[$cat] = 0;

                                // For Tukar Tambah, use absolute price difference
                                $pricePerItem = ($catLower === 'tukar_tambah')
                                    ? abs($sellingPrice)
                                    : $sellingPrice - $itemDiscount;

                                $totalItemPrice = $pricePerItem * $qty;

                                if ($catLower === 'tukar_tambah') {
                                    $productTradeSelisih += abs($sellingPrice) * $qty;
                                }

                                $mapRp[$cat] += $totalItemPrice;

                                $soldDetails[$cat][$productName !== '' ? $productName : 'Unknown non-hp'] = ($soldDetails[$cat][$productName !== '' ? $productName : 'Unknown non-hp'] ?? 0) + $qty;
                            }
                        };

                        foreach ($nhpQuery->orderBy('stock_out_non_hp_items.id', 'asc')->cursor() as $item) {
                            $catLower = $resolveActualCategory($item->trx_category, $item->trx_notes, $item->trx_sales_account);

                            if (in_array($catLower, ['refund', 'retur', 'angkat_barang', 'tukar_unit', 'tukar_tambah', 'downgrade'])) {
                                $key = $catLower === 'downgrade' ? 'out_dg' : $catLower;
                                $activityDetails[$key][] = [
                                    'name' => ($item->product_name ?? 'Unknown') . " (Qty: {$item->quantity})",
                                    'imei' => null,
                                    'price' => (float) $item->selling_price
                                ];
                            }

                            $qty = (int) $item->quantity;
                            $totalNhpItems += $qty;
                            $did = $item->distributor_id;

                            if ($did) {
                                $applyNhpStats(
                                    $did,
                                    $catLower,
                                    $qty,
                                    (string) ($item->product_name ?? ''),
                                    (string) ($item->product_brand ?? ''),
                                    (float) ($item->selling_price ?? 0),
                                    (float) ($item->item_discount ?? 0)
                                );
                            } else {
                                $lType = $item->trx_branch_id ? 'b' : ($item->trx_warehouse_id ? 'w' : ($item->trx_online_shop_id ? 'o' : 'n'));
                                $lId = $item->trx_branch_id ?: ($item->trx_warehouse_id ?: ($item->trx_online_shop_id ?: 0));
                                $cKey = "{$item->product_id}_{$lType}_{$lId}";

                                if (!isset($pendingLogKeys[$cKey])) {
                                    $pendingLogKeys[$cKey] = [
                                        'product_id' => $item->product_id,
                                        'branch_id' => $item->trx_branch_id,
                                        'warehouse_id' => $item->trx_warehouse_id,
                                        'online_shop_id' => $item->trx_online_shop_id,
                                    ];
                                }

                                $pendingNhpItems[] = [
                                    'cKey' => $cKey,
                                    'catLower' => $catLower,
                                    'qty' => $qty,
                                    'product_name' => (string) ($item->product_name ?? ''),
                                    'product_brand' => (string) ($item->product_brand ?? ''),
                                    'selling_price' => (float) ($item->selling_price ?? 0),
                                    'item_discount' => (float) ($item->item_discount ?? 0),
                                ];
                            }
                        }

                        // Batch-resolve fallback inventory_logs after cursor() closes (eliminates N+1)
                        $pendingByLoc = ['branch' => [], 'warehouse' => [], 'online_shop' => [], 'none' => []];
                        foreach ($pendingLogKeys as $cKey => $meta) {
                            if (array_key_exists($cKey, $nhpLogMemo)) {
                                continue;
                            }
                            $nhpLogMemo[$cKey] = null; // default if no log found
                            if ($meta['branch_id']) {
                                $pendingByLoc['branch'][$cKey] = $meta;
                            } elseif ($meta['warehouse_id']) {
                                $pendingByLoc['warehouse'][$cKey] = $meta;
                            } elseif ($meta['online_shop_id']) {
                                $pendingByLoc['online_shop'][$cKey] = $meta;
                            } else {
                                $pendingByLoc['none'][$cKey] = $meta;
                            }
                        }

                        foreach (['branch' => 'branch_id', 'warehouse' => 'warehouse_id', 'online_shop' => 'online_shop_id'] as $locType => $locCol) {
                            if (empty($pendingByLoc[$locType])) {
                                continue;
                            }
                            foreach (array_chunk($pendingByLoc[$locType], 500, true) as $chunk) {
                                $placeholders = [];
                                $bindings = [];
                                $keyByPair = [];
                                foreach ($chunk as $cKey => $meta) {
                                    $placeholders[] = '(?, ?)';
                                    $bindings[] = (int) $meta['product_id'];
                                    $bindings[] = (int) $meta[$locCol];
                                    $keyByPair[$meta['product_id'] . '_' . $meta[$locCol]] = $cKey;
                                }
                                $inSql = implode(', ', $placeholders);
                                $rows = DB::select(
                                    "SELECT DISTINCT ON (product_id, {$locCol}) product_id, {$locCol}, distributor_id
                                     FROM inventory_logs
                                     WHERE type = 'in' AND (product_id, {$locCol}) IN ({$inSql})
                                     ORDER BY product_id, {$locCol}, created_at DESC, id DESC",
                                    $bindings
                                );
                                foreach ($rows as $row) {
                                    $pairKey = $row->product_id . '_' . $row->{$locCol};
                                    if (isset($keyByPair[$pairKey])) {
                                        $nhpLogMemo[$keyByPair[$pairKey]] = $row->distributor_id ?? null;
                                    }
                                }
                            }
                        }

                        if (!empty($pendingByLoc['none'])) {
                            foreach (array_chunk($pendingByLoc['none'], 500, true) as $chunk) {
                                $productIds = array_values(array_unique(array_map(fn($m) => (int) $m['product_id'], $chunk)));
                                $keyByProd = [];
                                foreach ($chunk as $cKey => $meta) {
                                    $keyByProd[(int) $meta['product_id']] = $cKey;
                                }
                                $placeholders = implode(', ', array_fill(0, count($productIds), '?'));
                                $rows = DB::select(
                                    "SELECT DISTINCT ON (product_id) product_id, distributor_id
                                     FROM inventory_logs
                                     WHERE type = 'in' AND product_id IN ({$placeholders})
                                     ORDER BY product_id, created_at DESC, id DESC",
                                    $productIds
                                );
                                foreach ($rows as $row) {
                                    $pid = (int) $row->product_id;
                                    if (isset($keyByProd[$pid])) {
                                        $nhpLogMemo[$keyByProd[$pid]] = $row->distributor_id ?? null;
                                    }
                                }
                            }
                        }

                        foreach ($pendingNhpItems as $pItem) {
                            $applyNhpStats(
                                $nhpLogMemo[$pItem['cKey']] ?? null,
                                $pItem['catLower'],
                                $pItem['qty'],
                                $pItem['product_name'],
                                $pItem['product_brand'],
                                $pItem['selling_price'],
                                $pItem['item_discount']
                            );
                        }
                        unset($pendingLogKeys, $pendingNhpItems);
                        }
                        $__profEnd();





                        if (!$isLite) {
                            // IMEI Stock - current available stock
                            $alStock = DB::table('product_details')
                                ->join('products', 'product_details.product_id', '=', 'products.id')
                                ->leftJoin('distributors', 'product_details.distributor_id', '=', 'distributors.id')
                                ->where('product_details.status', 'available')
                                ->when($requestedDistributorId, fn($q) => $q->where('product_details.distributor_id', $requestedDistributorId));

                            $applyStockScope($alStock);
                            foreach ($alStock->select('products.name', 'product_details.distributor_id', DB::raw('count(*) as qty'))->groupBy('products.name', 'product_details.distributor_id')->get() as $s) {
                                $cat = $getCategoryByItem($s->distributor_id, false, $s->name);
                                $cleanName = trim($s->name);
                                if (!isset($rawStockDetails[$cat]))
                                    $rawStockDetails[$cat] = [];
                                if (!isset($stockReport[$cat]))
                                    $stockReport[$cat] = 0;
                                $rawStockDetails[$cat][$cleanName] = ($rawStockDetails[$cat][$cleanName] ?? 0) + $s->qty;
                                $stockReport[$cat] += $s->qty;
                            }

                            // Use a slightly more optimized approach for NHP stock to find distributors
                            $oStock = DB::table('inventories')
                                ->join('products', 'inventories.product_id', '=', 'products.id')
                                ->where('inventories.quantity', '>', 0)
                                ->when($requestedDistributorId, fn($q) => $q->where('inventories.distributor_id', $requestedDistributorId));
                            $applyStockScope($oStock);

                            $oStockItems = $oStock->select('products.name', 'inventories.quantity', 'inventories.distributor_id', 'inventories.product_id', 'inventories.placement_type', 'inventories.placement_id')->get();

                            $oStockLogMemo = [];
                            foreach ($oStockItems as $s) {
                                $did = $s->distributor_id;

                                // Fallback to logs if distributor_id is missing in inventories table - Memoized to fix N+1 latency
                                if (!$did) {
                                    $lType = strtolower($s->placement_type ?? '');
                                    $lId = $s->placement_id;
                                    $cKey = "{$s->product_id}_{$lType}_{$lId}";

                                    if (array_key_exists($cKey, $oStockLogMemo)) {
                                        $did = $oStockLogMemo[$cKey];
                                    } else {
                                        $lastLog = DB::table('inventory_logs')
                                            ->where('product_id', $s->product_id)
                                            ->where('type', 'in')
                                            ->where(function ($q) use ($s) {
                                                $pt = strtolower($s->placement_type ?? '');
                                                if (str_contains($pt, 'branch'))
                                                    $q->where('branch_id', $s->placement_id);
                                                elseif (str_contains($pt, 'warehouse'))
                                                    $q->where('warehouse_id', $s->placement_id);
                                                elseif (str_contains($pt, 'online_shop'))
                                                    $q->where('online_shop_id', $s->placement_id);
                                            })
                                            ->latest()
                                            ->first();
                                        $did = $lastLog->distributor_id ?? null;
                                        $oStockLogMemo[$cKey] = $did;
                                    }
                                }

                                $cat = $getCategoryByItem($did, false, $s->name);
                                $cleanName = trim($s->name);
                                $qty = (int) $s->quantity;
                                if (!isset($rawStockDetails[$cat]))
                                    $rawStockDetails[$cat] = [];
                                if (!isset($stockReport[$cat]))
                                    $stockReport[$cat] = 0;
                                $rawStockDetails[$cat][$cleanName] = ($rawStockDetails[$cat][$cleanName] ?? 0) + $qty;
                                $stockReport[$cat] += $qty;
                            }
                        }

                        // 4. Final Totals

                        // Recalculate omset_bersih using activityDetails item prices for 100% accuracy
                        $activityDeductions = 0;
                        foreach (['refund', 'retur', 'angkat_barang', 'downgrade', 'in_tt'] as $actCat) {
                            foreach ($activityDetails[$actCat] ?? [] as $actItem) {
                                $activityDeductions += (float) ($actItem['price'] ?? 0);
                            }
                        }
                        $selisihTT = $tradeSelisih > 0 ? $tradeSelisih : $productTradeSelisih;

                        $tradeOutVal = isset($totalTradeOutgoing) && $totalTradeOutgoing > 0 ? $totalTradeOutgoing : $selisihTT;
                        $paymentTotal = $baseSalesOnly + $tradeOutVal + (isset($totalDowngradeOutgoing) ? $totalDowngradeOutgoing : 0);

                        // Sync with Dashboard: Omset Bersih = Total Omset - All Deductions
                        $omsetBersih = $paymentTotal - $totalTradeIncoming - (isset($totalDowngradeIncoming) ? $totalDowngradeIncoming : 0) - $deductions;

                        return [
                            'audit_stats' => [
                                'sudah_diaudit' => $totalSudahDiaudit,
                                'belum_diaudit' => $totalBelumDiaudit,
                                'total_cancel' => $totalCancelGlobal,
                                'total_transaksi' => $totalTransaksi
                            ],
                            'payments' => $pSums,
                            'payment_total' => $paymentTotal,
                            'omset_bersih' => $omsetBersih,
                            'dist_map' => $map,
                            'dist_map_rp' => $mapRp,
                            'stock_report' => $stockReport,
                            'stock_details' => $rawStockDetails,
                            'sold_details' => $soldDetails,
                            'activities' => [
                                'tukar_unit' => $isLite ? $activityCountsLite['tukar_unit'] : count($activityDetails['tukar_unit'] ?? []),
                                'tukar_tambah' => $isLite ? $activityCountsLite['tukar_tambah'] : count($activityDetails['tukar_tambah'] ?? []),
                                'downgrade' => $isLite ? $activityCountsLite['downgrade'] : count($activityDetails['downgrade'] ?? []),
                                'refund' => $isLite ? $activityCountsLite['refund'] : count($activityDetails['refund'] ?? []),
                                'retur' => $isLite ? $activityCountsLite['retur'] : count($activityDetails['retur'] ?? []),
                                'angkat_barang' => $isLite ? $activityCountsLite['angkat_barang'] : count($activityDetails['angkat_barang'] ?? []),
                                'in_tt' => $isLite ? $activityCountsLite['in_tt'] : count($activityDetails['in_tt'] ?? []),
                                'in_dg' => $isLite ? $activityCountsLite['in_dg'] : count($activityDetails['in_dg'] ?? []),
                                'out_dg' => $isLite ? $activityCountsLite['out_dg'] : count($activityDetails['out_dg'] ?? []),
                                'balancing' => $totalBalancingGlobal ?? 0,
                                'details' => $activityDetails
                            ],
                            'debug' => [
                                'requested_branch_id' => $requestedBranchId,
                                'requested_online_shop_id' => $requestedOnlineShopId,
                                'resolved_target_id' => $requestedBranchId ? (string) $requestedBranchId : ($requestedOnlineShopId ? (string) $requestedOnlineShopId : 'ALL'),
                                'total_payments_found' => $paymentTotal,
                                'omset_bersih' => $omsetBersih,
                                'total_hp_items' => $totalHpItems,
                                'total_nhp_items' => $totalNhpItems,
                                'date_range' => [$startDate, $endDate],
                                'is_unrestricted' => $isUnrestricted,
                                'current_roles' => $currentRoles,
                                'dist_map_rp' => $mapRp,
                                'dist_map' => $map,
                                '_calc_debug' => [
                                    'baseSalesOnly' => $baseSalesOnly,
                                    'tradeSelisih' => $tradeSelisih,
                                    'productTradeSelisih' => $productTradeSelisih,
                                    'selisihTT_used' => $selisihTT,
                                    'deductions' => $deductions,
                                    'activityDeductions' => $activityDeductions,
                                    'paymentTotal_formula' => "baseSalesOnly({$baseSalesOnly}) + selisihTT({$selisihTT}) = {$paymentTotal}",
                                    'omsetBersih_formula' => "baseSalesOnly({$baseSalesOnly}) - deductions({$deductions}) = {$omsetBersih}",
                                ],
                                ...($__profActive ? ['profile' => $__profStats] : []),
                            ]
                        ];
                    } catch (\Throwable $e) {
                        return [
                            'payment_total' => 0,
                            'debug' => [
                                'error' => $e->getMessage() . ' | ROLES: ' . implode(',', $currentRoles),
                                'resolved_target_id' => 'ERROR',
                                'is_unrestricted' => $isUnrestricted ?? false,
                                'current_roles' => $currentRoles
                            ]
                        ];
                    }
                }
            ], 30000);
            ;




            $receiptIds = collect($paginatedSales->items())->pluck('receipt_id')->unique()->toArray();
            $ttData = \App\Models\TukarTambah::with(['incomingProductType.brand', 'distributor'])
                ->whereIn('receipt_id', $receiptIds)
                ->get()
                ->keyBy(fn($item) => strtolower(trim($item->receipt_id)));
            $dgData = \App\Models\Downgrade::with(['incomingProductType.brand', 'distributor'])
                ->whereIn('receipt_id', $receiptIds)
                ->get()
                ->keyBy(fn($item) => strtolower(trim($item->receipt_id)));
            $ueData = \App\Models\UnitExchange::with(['incomingProductType.brand', 'distributor'])
                ->whereIn('receipt_id', $receiptIds)
                ->get()
                ->keyBy(fn($item) => strtolower(trim($item->receipt_id)));
            $rfData = \App\Models\Refund::whereIn('receipt_id', $receiptIds)
                ->get()
                ->keyBy(fn($item) => strtolower(trim($item->receipt_id)));

            // Batch-load any fallback non-HP products referenced in JSON column to prevent N+1 Product::find
            $fallbackNonHpProductIds = collect($paginatedSales->items())
                ->filter(fn($t) => $t->nonHpDetails->isEmpty() && is_array($t->non_hp_items))
                ->flatMap(fn($t) => collect($t->non_hp_items)->pluck('product_id'))
                ->filter()
                ->unique()
                ->values()
                ->all();
            $fallbackProducts = !empty($fallbackNonHpProductIds)
                ? \App\Models\Product::whereIn('id', $fallbackNonHpProductIds)->get()->keyBy('id')
                : collect();

            // Batch-load original transactions for refund_dp & balancing to prevent N+1 queries inside map()
            $pageItems = collect($paginatedSales->items());
            $parentDpIds = $pageItems
                ->filter(fn($t) => strtolower($t->category) === 'refund_dp' && !empty($t->parent_dp_id))
                ->pluck('parent_dp_id')
                ->unique()
                ->values()
                ->all();
            $parentDpMap = !empty($parentDpIds)
                ? \App\Models\StockOut::with(['items.product', 'nonHpDetails.product'])->whereIn('id', $parentDpIds)->get()->keyBy('id')
                : collect();

            $refundDpCustomers = $pageItems
                ->filter(fn($t) => strtolower($t->category) === 'refund_dp' && empty($t->parent_dp_id) && !empty($t->customer_name))
                ->pluck('customer_name')
                ->unique()
                ->values()
                ->all();
            $dpByCustomerMap = !empty($refundDpCustomers)
                ? \App\Models\StockOut::with(['items.product', 'nonHpDetails.product'])
                    ->whereIn('customer_name', $refundDpCustomers)
                    ->where('category', 'dp')
                    ->latest()
                    ->get()
                    ->groupBy('customer_name')
                : collect();

            $balancingCustomers = $pageItems
                ->filter(fn($t) => strtolower($t->category) === 'balancing' && !empty($t->customer_name))
                ->pluck('customer_name')
                ->unique()
                ->values()
                ->all();
            $balancingOrigMap = !empty($balancingCustomers)
                ? \App\Models\StockOut::with(['items.product'])
                    ->whereIn('customer_name', $balancingCustomers)
                    ->whereNotIn('category', ['balancing', 'refund', 'cancel_penjualan', 'angkat_barang'])
                    ->latest()
                    ->get()
                    ->groupBy('customer_name')
                : collect();

            $dailySales = $pageItems->map(function ($trx) use ($branches, $onlineShops, $warehouses, $questions, $paymentMethods, $distributors, $productTypes, $fallbackProducts, $ttData, $dgData, $ueData, $rfData, $parentDpMap, $dpByCustomerMap, $balancingOrigMap) {
                $details = [];
                $catLower = strtolower($trx->category);
                $receiptId = $trx->receipt_id;
                $cleanReceiptKey = strtolower(trim($receiptId ?? ''));
                $isNeg = in_array($catLower, ['tukar_tambah', 'downgrade', 'refund', 'angkat_barang']);

                // Pre-identify exchange data
                $exchangeInfo = null;
                $exchangeType = '';
                if ($catLower === 'tukar_tambah') {
                    $exchangeInfo = $ttData->get($cleanReceiptKey) ?? $ttData->get($receiptId);
                    $exchangeType = 'TUKAR TAMBAH';
                } elseif ($catLower === 'downgrade') {
                    $exchangeInfo = $dgData->get($cleanReceiptKey) ?? $dgData->get($receiptId);
                    $exchangeType = 'DOWNGRADE';
                } elseif ($catLower === 'tukar_unit') {
                    $exchangeInfo = $ueData->get($cleanReceiptKey) ?? $ueData->get($receiptId);
                    $exchangeType = 'TUKAR UNIT';
                } elseif ($catLower === 'refund') {
                    $exchangeInfo = $rfData->get($cleanReceiptKey) ?? $rfData->get($receiptId);
                    $exchangeType = 'REFUND';
                }

                if ($exchangeInfo && in_array($catLower, ['tukar_tambah', 'downgrade', 'tukar_unit'])) {
                    $isMulti = false;
                    if ($catLower === 'tukar_tambah' && !empty($exchangeInfo->incoming_items)) {
                        $inItemsRaw = is_string($exchangeInfo->incoming_items) ? json_decode($exchangeInfo->incoming_items, true) : $exchangeInfo->incoming_items;
                        if (is_array($inItemsRaw) && count($inItemsRaw) > 0) {
                            $isMulti = true;
                            foreach ($inItemsRaw as $inItem) {
                                $inProdType = $productTypes->get($inItem['product_type_id'] ?? 0);
                                $inDist = $distributors->get($inItem['distributor_id'] ?? $exchangeInfo->distributor_id);
                                $imeis = $inItem['imeis'] ?? [];
                                if (empty($imeis))
                                    $imeis = ['-'];
                                foreach ($imeis as $imeiStr) {
                                    $details[] = [
                                        'name' => "IN: " . ($inProdType->name ?? 'Unit Konsumen'),
                                        'qty' => 1,
                                        'price' => (float) ($inItem['buy_price'] ?? 0),
                                        'brand' => $inProdType->brand->name ?? '-',
                                        'type' => 'IN',
                                        'is_hp' => true,
                                        'imei' => $imeiStr,
                                        'distributor_name' => $inDist->name ?? 'Konsumen',
                                        'condition' => $inItem['condition'] ?? 'second',
                                        'storage' => $inItem['storage'] ?? '-',
                                        'is_incoming' => true,
                                        'category' => $trx->category
                                    ];
                                }
                            }
                        }
                    }
                    if (!$isMulti) {
                        $inProd = ($exchangeInfo->incomingProductType->name ?? 'Unit Konsumen');
                        $inImei = $exchangeInfo->incoming_imei ?? '-';
                        // Add the single incoming item to the details array
                        $details[] = [
                            'name' => "IN: " . $inProd,
                            'qty' => 1,
                            'price' => (float) ($exchangeInfo->incoming_cost_price ?? 0),
                            'brand' => $exchangeInfo->incomingProductType->brand->name ?? '-',
                            'type' => 'IN',
                            'is_hp' => true,
                            'imei' => $inImei,
                            'distributor_name' => $exchangeInfo->distributor->name ?? 'Konsumen',
                            'condition' => $exchangeInfo->incoming_condition ?? 'second',
                            'storage' => $exchangeInfo->incoming_storage ?? '-',
                            'is_incoming' => true,
                            'category' => $trx->category
                        ];
                    }
                }

                $trxProportion = 1.0;
                $bundlePriceProportion = 1.0;
                $bundleOriginalProportion = 1.0;
                $hasTargetedBundleAdjustment = false;
                $isBundleNote = static function (?string $note): bool {
                    $n = strtolower((string) ($note ?? ''));
                    return str_contains($n, 'paket') || str_contains($n, 'bundle');
                };

                $isStandardSale = !in_array($catLower, ['refund', 'angkat_barang', 'cancel_penjualan', 'tukar_unit', 'tukar_tambah']);
                if ($isStandardSale) {
                    $priceTarget = in_array($catLower, ['dp', 'pelunasan_dp'])
                        ? max(0, abs((float) ($trx->paid_amount ?? 0)))
                        : max(0, abs((float) ($trx->selling_price ?? 0)));

                    $spTotal = 0;
                    if ($trx->split_payments) {
                        $sData = is_string($trx->split_payments) ? json_decode($trx->split_payments, true) : $trx->split_payments;
                        if (is_array($sData)) {
                            foreach ($sData as $sp) {
                                $spTotal += abs((float) ($sp['amount'] ?? 0));
                            }
                        }
                    }
                    $targetOmset = ($spTotal > 0) ? min($spTotal, $priceTarget) : $priceTarget;

                    $sumItemsRaw = 0;
                    $sumBundleRaw = 0;
                    $sumNonBundleRaw = 0;
                    foreach ($trx->items as $i) {
                        $lineTotal = max(0, (float) ($i->pivot?->selling_price ?? $i->selling_price ?? 0) - (float) ($i->pivot?->item_discount ?? 0));
                        $sumItemsRaw += $lineTotal;
                        if ($trx->is_bundle && $isBundleNote($i->pivot?->notes)) {
                            $sumBundleRaw += $lineTotal;
                        } else {
                            $sumNonBundleRaw += $lineTotal;
                        }
                    }
                    foreach ($trx->nonHpDetails as $i) {
                        $lineTotal = max(0, (float) ($i->selling_price ?? 0) - (float) ($i->item_discount ?? 0)) * max(1, (int) $i->quantity);
                        $sumItemsRaw += $lineTotal;
                        if ($trx->is_bundle && $isBundleNote($i->notes)) {
                            $sumBundleRaw += $lineTotal;
                        } else {
                            $sumNonBundleRaw += $lineTotal;
                        }
                    }

                    if ($sumItemsRaw > 0 && $targetOmset > 0 && abs($sumItemsRaw - $targetOmset) > 0.01) {
                        $globalDisc = max(0, (float) ($trx->global_discount_value ?? 0));
                        $bundleNetTarget = $targetOmset - $sumNonBundleRaw;
                        $bundleOrigTarget = ($targetOmset + $globalDisc) - $sumNonBundleRaw;

                        if ($trx->is_bundle && $sumBundleRaw > 0 && $bundleNetTarget > 0) {
                            // Keep non-bundle unit prices exact; absorb bundle promo price / discount on bundle items
                            $hasTargetedBundleAdjustment = true;
                            $bundlePriceProportion = $bundleNetTarget / $sumBundleRaw;
                            $bundleOriginalProportion = ($bundleOrigTarget > 0) ? ($bundleOrigTarget / $sumBundleRaw) : $bundlePriceProportion;
                        } else {
                            $trxProportion = $targetOmset / $sumItemsRaw;
                        }
                    }
                }

                foreach ($trx->items as $item) {
                    $dId = $item->distributor_id ?? $item->pivot?->distributor_id;
                    $dist = $dId ? $distributors->get($dId) : null;
                    $dName = $dist ? ($dist->name ?? 'KOSONG') : ($item->supplier_name ?? 'KOSONG');
                    $rawUnitSelling = (float) ($item->pivot?->selling_price ?? $item->selling_price ?? 0);
                    $rawItemDiscount = (float) ($item->pivot?->item_discount ?? 0);
                    $basePrice = $rawUnitSelling - $rawItemDiscount;
                    $origUnitPrice = $rawUnitSelling;

                    if ($isStandardSale) {
                        if ($hasTargetedBundleAdjustment) {
                            if ($isBundleNote($item->pivot?->notes)) {
                                $basePrice = round($basePrice * $bundlePriceProportion);
                                $origUnitPrice = round($origUnitPrice * $bundleOriginalProportion);
                            }
                        } else {
                            $basePrice *= $trxProportion;
                        }
                    }

                    if ($basePrice <= 0 && in_array(strtolower($trx->category), ['angkat_barang', 'refund', 'tukar_unit', 'tukar_tambah', 'downgrade'])) {
                        $basePrice = (float) ($item->cost_price ?? 0);
                    }

                    $pName = ($trx->is_bundle ? '📦 ' : '') . ($item->product?->name ?? 'Unknown HP');
                    $pImei = $item->imei ?? '-';

                    if ($exchangeInfo && in_array($catLower, ['tukar_tambah', 'downgrade', 'tukar_unit'])) {
                        $pName = "OUT: " . $pName;
                    } elseif (in_array($catLower, ['refund', 'angkat_barang'])) {
                        $pName = "IN: " . $pName;
                    }

                    $details[] = [
                        'name' => $pName,
                        'qty' => 1,
                        'price' => $basePrice,
                        'original_price' => $origUnitPrice,
                        'item_discount' => $rawItemDiscount,
                        'brand' => $item->product?->brand ?? '-',
                        'type' => 'HP',
                        'is_hp' => true,
                        'imei' => $pImei,
                        'distributor_name' => $dName,
                        'ram' => $item->storage,
                        'storage' => $item->storage,
                        'color' => $item->color ?? null,
                        'condition' => $item->condition,
                        'notes' => $item->pivot?->notes,
                        'category' => $trx->category
                    ];
                }
                foreach ($trx->nonHpDetails as $item) {
                    $qty = $item->quantity;
                    $rawUnitSelling = (float) ($item->selling_price ?? 0);
                    $rawItemDiscount = (float) ($item->item_discount ?? 0);
                    $price = $rawUnitSelling - $rawItemDiscount;
                    $origUnitPrice = $rawUnitSelling;
                    if ($isStandardSale) {
                        if ($hasTargetedBundleAdjustment) {
                            if ($isBundleNote($item->notes)) {
                                $price = round($price * $bundlePriceProportion);
                                $origUnitPrice = round($origUnitPrice * $bundleOriginalProportion);
                            }
                        } else {
                            $price *= $trxProportion;
                        }
                    }
                    $did = $item->distributor_id;
                    if (!$did && $item->product) {
                        $did = $item->product->distributor_id;
                    }
                    $dist = $did ? $distributors->get($did) : null;
                    $dName = $dist ? ($dist->name ?? 'KOSONG') : ($item->supplier_name ?? 'KOSONG');

                    $details[] = [
                        'name' => ($trx->is_bundle ? '📦 ' : '') . ($item->product?->name ?? 'Item Non-HP'),
                        'qty' => $qty,
                        'price' => $price,
                        'original_price' => $origUnitPrice,
                        'item_discount' => $rawItemDiscount,
                        'brand' => $item->product?->brand ?? '-',
                        'type' => 'Item',
                        'is_hp' => false,
                        'imei' => '-',
                        'distributor_name' => $dName,
                        'notes' => $item->notes,
                        'category' => $trx->category
                    ];
                }

                if (empty($details) && $trx->non_hp_items && is_array($trx->non_hp_items)) {
                    foreach ($trx->non_hp_items as $item) {
                        $pId = $item['product_id'] ?? null;
                        $prod = $pId ? $fallbackProducts->get($pId) : null;

                        $details[] = [
                            'name' => ($trx->is_bundle ? '📦 ' : '') . ($prod->name ?? 'Item Non-HP'),
                            'qty' => $item['quantity'] ?? 1,
                            'price' => $item['selling_price'] ?? 0,
                            'original_price' => (float) ($item['selling_price'] ?? 0),
                            'item_discount' => (float) ($item['item_discount'] ?? 0),
                            'brand' => $prod->brand ?? '-',
                            'type' => 'Item',
                            'is_hp' => false,
                            'imei' => '-',
                            'distributor_name' => '-',
                            'notes' => $item['notes'] ?? null,
                            'category' => $trx->category
                        ];
                    }
                }

                if ($catLower === 'dp' && empty($details)) {
                    $noteParts = explode("\n", $trx->notes ?? '', 2);
                    $actualNote = isset($noteParts[1]) ? trim($noteParts[1]) : (trim($noteParts[0]) ?: null);

                    $dpDate = $trx->created_at ? $trx->created_at->format('d M Y') : '-';
                    $custName = trim($trx->customer_name ?? $trx->receiver_name ?? '');
                    
                    $productNameStr = trim($noteParts[0]);
                    if (!$productNameStr || strtolower($productNameStr) === 'dp') {
                        $itemName = "DP : " . ($custName ? $custName . " " : "") . $dpDate;
                    } else {
                        $itemName = str_ireplace('pstore unit', '', $productNameStr);
                    }

                    $dpAmt = (float) $trx->dp_amount;
                    $paidAmt = (float) $trx->paid_amount;
                    $sellAmt = (float) $trx->selling_price;
                    $finalItemPrice = $dpAmt > 0 ? $dpAmt : ($paidAmt > 0 ? $paidAmt : $sellAmt);

                    $details[] = [
                        'name' => $itemName,
                        'qty' => 1,
                        'price' => $finalItemPrice,
                        'original_price' => $finalItemPrice,
                        'item_discount' => 0,
                        'brand' => '-',
                        'type' => 'DP',
                        'is_hp' => true,
                        'imei' => '-',
                        'distributor_name' => '-',
                        'ram' => '-',
                        'storage' => '-',
                        'condition' => '-',
                        'notes' => $actualNote,
                        'category' => $trx->category
                    ];
                }

                if ($catLower === 'refund_dp' && empty($details)) {
                    // Try to find the original DP transaction (from pre-loaded batch maps)
                    $originalTrx = null;
                    if (isset($trx->parent_dp_id)) {
                        $originalTrx = $parentDpMap->get($trx->parent_dp_id);
                    }

                    if (!$originalTrx && $trx->customer_name) {
                        $originalTrx = ($dpByCustomerMap->get($trx->customer_name) ?? collect())
                            ->first(fn($c) => $c->id !== $trx->id && $c->created_at <= $trx->created_at);
                    }

                    $distName = '-';
                    $imei = '-';
                    $brand = '-';
                    $prodName = 'Refund DP';
                    $isHp = false;

                    if ($originalTrx) {
                        if ($originalTrx->items && $originalTrx->items->isNotEmpty()) {
                            $firstItem = $originalTrx->items->first();
                            $dId = $firstItem->distributor_id ?? $firstItem->pivot?->distributor_id;
                            $dist = $dId ? $distributors->get($dId) : null;
                            $distName = $dist ? $dist->name : ($firstItem->supplier_name ?? '-');
                            $imei = $firstItem->imei ?? '-';
                            $brand = $firstItem->product?->brand ?? '-';
                            $prodName = 'Refund DP: ' . ($firstItem->product?->name ?? 'Item');
                            $isHp = true;
                        } elseif ($originalTrx->nonHpDetails && $originalTrx->nonHpDetails->isNotEmpty()) {
                            $firstItem = $originalTrx->nonHpDetails->first();
                            $dId = $firstItem->distributor_id ?? null;
                            $dist = $dId ? $distributors->get($dId) : null;
                            $distName = $dist ? $dist->name : '-';
                            $brand = $firstItem->product?->brand ?? '-';
                            $prodName = 'Refund DP: ' . ($firstItem->product?->name ?? 'Item Non-HP');
                        } else {
                            $noteParts = explode("\n", $originalTrx->notes ?? '', 2);
                            $productNameStr = trim($noteParts[0]);
                            if ($productNameStr && strtolower($productNameStr) !== 'dp') {
                                $prodName = 'Refund DP: ' . str_ireplace('pstore unit', '', $productNameStr);
                                $isHp = true;
                            }
                        }
                    }

                    $finalItemPrice = -abs((float) ($trx->paid_amount ?: $trx->selling_price));

                    $details[] = [
                        'name' => $prodName,
                        'qty' => 1,
                        'price' => $finalItemPrice,
                        'original_price' => $finalItemPrice,
                        'item_discount' => 0,
                        'brand' => $brand,
                        'type' => 'Refund DP',
                        'is_hp' => $isHp,
                        'imei' => $imei,
                        'distributor_name' => $distName,
                        'ram' => '-',
                        'storage' => '-',
                        'condition' => '-',
                        'notes' => $trx->notes,
                        'category' => 'refund_dp'
                    ];
                }

                if ($catLower === 'balancing' && empty($details)) {
                    // Try to find the original transaction for this customer (from pre-loaded batch map)
                    $originalTrx = $trx->customer_name
                        ? ($balancingOrigMap->get($trx->customer_name) ?? collect())
                            ->first(fn($c) => $c->id !== $trx->id && $c->created_at <= $trx->created_at)
                        : null;

                    $distName = '-';
                    $imei = '-';
                    $brand = '-';
                    $prodName = 'Balancing Pembayaran';
                    $isHp = false;

                    if ($originalTrx) {
                        if (!$trx->customer_wa)
                            $trx->customer_wa = $originalTrx->customer_wa ?? $originalTrx->customer_phone;
                        if (!$trx->customer_phone)
                            $trx->customer_phone = $originalTrx->customer_phone ?? $originalTrx->customer_wa;

                        if ($originalTrx->items->isNotEmpty()) {
                            $firstItem = $originalTrx->items->first();
                            $dId = $firstItem->distributor_id ?? $firstItem->pivot?->distributor_id;
                            $dist = $dId ? $distributors->get($dId) : null;
                            $distName = $dist ? $dist->name : ($firstItem->supplier_name ?? '-');
                            $imei = $firstItem->imei ?? '-';
                            $brand = $firstItem->product?->brand ?? '-';
                            $prodName = 'Balancing: ' . ($firstItem->product?->name ?? 'Item');
                            $isHp = true;
                        }
                    }

                    $details[] = [
                        'name' => $prodName,
                        'qty' => 1,
                        'price' => (float) $trx->selling_price,
                        'original_price' => (float) $trx->selling_price,
                        'item_discount' => 0,
                        'brand' => $brand,
                        'type' => 'Balancing',
                        'is_hp' => $isHp,
                        'imei' => $imei,
                        'distributor_name' => $distName,
                        'ram' => '-',
                        'storage' => '-',
                        'condition' => '-',
                        'notes' => $trx->notes
                    ];
                }

                // DISABLED GROUPING LOGIC FOR BUNDLES: Keep items individual as requested
                /*
                if ($trx->is_bundle) {
                    $grouped = [];
                    $bundles = [];
                    $fallbackBundleName = $trx->bundle_description ?: 'Paket Bundling';

                    // Prepare bundle components for smarter matching (historical data)
                    $bundleComponents = [];
                    if ($fallbackBundleName) {
                        $descPart = str_replace('Paket Bundling:', '', $fallbackBundleName);
                        $bundleComponents = array_map('trim', explode(',', $descPart));
                    }

                    foreach ($details as $d) {
                        $bundleTag = $d['notes'] ?? null;
                        $cleanName = str_replace('📦 ', '', $d['name']);

                        $isPartOfBundle = false;
                        $groupKey = $bundleTag;

                        if ($bundleTag && ($bundleTag === $fallbackBundleName || str_contains(strtolower($bundleTag), 'bundle') || str_contains(strtolower($bundleTag), 'paket'))) {
                            $isPartOfBundle = true;
                        } else if (!$bundleTag && !empty($bundleComponents)) {
                            // Try fuzzy match against remaining components for historical data
                            foreach ($bundleComponents as $idx => $comp) {
                                if (!empty($comp) && (str_contains(strtolower($cleanName), strtolower($comp)) || str_contains(strtolower($comp), strtolower($cleanName)))) {
                                    $isPartOfBundle = true;
                                    $groupKey = $fallbackBundleName;
                                    unset($bundleComponents[$idx]); // Consume this component
                                    break;
                                }
                            }
                        }

                        if ($isPartOfBundle && $groupKey) {
                            if (!isset($bundles[$groupKey])) {
                                $bundles[$groupKey] = [
                                    'name' => '📦 ' . $groupKey,
                                    'qty' => 1,
                                    'price' => 0,
                                    'brand' => 'BUNDLE',
                                    'type' => 'Bundle',
                                    'is_hp' => false,
                                    'imei' => [],
                                    'distributor_name' => [],
                                    'storage' => '-',
                                    'condition' => '-',
                                    'ram' => '-',
                                    'is_bundle' => true
                                ];
                            }
                            $bundles[$groupKey]['price'] += ($d['price'] * $d['qty']);
                            if ($d['imei'] && $d['imei'] !== '-') {
                                $bundles[$groupKey]['imei'][] = $d['imei'];
                                $bundles[$groupKey]['is_hp'] = true;
                            }
                            if ($d['distributor_name'] && $d['distributor_name'] !== 'KOSONG') {
                                $bundles[$groupKey]['distributor_name'][] = $d['distributor_name'];
                            }
                        } else {
                            $grouped[] = $d;
                        }
                    }

                    foreach ($bundles as $bName => $bData) {
                        $bData['imei'] = implode(', ', array_unique($bData['imei'])) ?: '-';
                        $bData['distributor_name'] = implode(', ', array_unique($bData['distributor_name'])) ?: 'KOSONG';
                        $grouped[] = $bData;
                    }

                    if (!empty($bundles)) {
                        $details = $grouped;
                    }
                }
                */

                $paymentMethodNames = [];
                if ($trx->payment_method_id) {
                    $pm = $paymentMethods->get($trx->payment_method_id);
                    if ($pm)
                        $paymentMethodNames[] = $pm->name;
                }
                if ($trx->split_payments) {
                    $splits = is_array($trx->split_payments) ? $trx->split_payments : json_decode($trx->split_payments, true);
                    if (is_array($splits)) {
                        foreach ($splits as $sp) {
                            $pmId = $sp['payment_method_id'] ?? ($sp['method_id'] ?? null);
                            if ($pmId) {
                                $pm = $paymentMethods->get($pmId);
                                if ($pm)
                                    $paymentMethodNames[] = $pm->name;
                            }
                        }
                    }
                }
                $finalPaymentMethods = implode(', ', array_unique($paymentMethodNames)) ?: '-';

                $detailedSplitPayments = [];
                if ($trx->split_payments) {
                    $splits = is_array($trx->split_payments) ? $trx->split_payments : json_decode($trx->split_payments, true);
                    if (is_array($splits)) {
                        foreach ($splits as $sp) {
                            $pmId = $sp['payment_method_id'] ?? ($sp['method_id'] ?? null);
                            $pm = $pmId ? $paymentMethods->get($pmId) : null;
                            $amt = (float) ($sp['amount'] ?? 0);
                            if (in_array($catLower, ['refund', 'angkat_barang'])) {
                                $amt = -abs($amt);
                            } elseif ($catLower !== 'balancing') {
                                $amt = abs($amt);
                            }
                            $detailedSplitPayments[] = [
                                'payment_method_id' => $pmId,
                                'method_name' => $pm->name ?? 'Unknown',
                                'amount' => $amt,
                            ];
                        }
                    }
                }

                $totalQty = collect($details)->sum('qty');

                $rawSellingPrice = (float) $trx->selling_price;
                if ($catLower === 'dp') {
                    $dpAmt = (float) $trx->dp_amount;
                    $paidAmt = (float) $trx->paid_amount;
                    $sellAmt = (float) $trx->selling_price;
                    $rawSellingPrice = $dpAmt > 0 ? $dpAmt : ($paidAmt > 0 ? $paidAmt : $sellAmt);
                } elseif ($catLower === 'pelunasan_dp') {
                    $rawSellingPrice = (float) $trx->paid_amount;
                }
                $priceOut = $rawSellingPrice;
                if ($exchangeInfo) {
                    $pIn = (float) ($exchangeInfo->incoming_cost_price ?? 0);
                    $pOut = (float) ($exchangeInfo->outgoing_price ?? 0);
                    if ($pOut == 0)
                        $pOut = (float) $trx->selling_price; // Fallback
                    $rawSellingPrice = $pOut - $pIn;
                    $priceOut = $pOut;
                }

                // Tukar Tambah: selisih harga = uang masuk ke toko (positif)
                // Downgrade, Refund, Angkat Barang: uang keluar dari toko (negatif)
                // Tukar Unit: selisih selalu 0
                if (in_array($catLower, ['refund', 'angkat_barang'])) {
                    $finalPrice = -abs($rawSellingPrice);
                } elseif (in_array($catLower, ['tukar_tambah', 'downgrade'])) {
                    $finalPrice = $priceOut;
                } elseif ($catLower === 'tukar_unit') {
                    $finalPrice = 0;
                } else {
                    $finalPrice = $rawSellingPrice;
                }

                $cash = 0;
                $transfer = 0;
                $edc = 0;

                if ($trx->split_payments) {
                    $splits = is_array($trx->split_payments) ? $trx->split_payments : json_decode($trx->split_payments, true);
                    if (is_array($splits)) {
                        foreach ($splits as $sp) {
                            $pmId = $sp['payment_method_id'] ?? ($sp['method_id'] ?? null);
                            $amt = (float) ($sp['amount'] ?? 0);
                            if (in_array($catLower, ['refund', 'angkat_barang'])) {
                                $amt = -abs($amt);
                            } elseif ($catLower === 'balancing') {
                                $amt = $amt; // Keep original sign for balancing
                            } else {
                                $amt = abs($amt);
                            }

                            $pm = $pmId ? $paymentMethods->get($pmId) : null;
                            $pmCat = strtolower($pm->category ?? '');
                            if ($pmCat === 'cash')
                                $cash += $amt;
                            elseif ($pmCat === 'transfer')
                                $transfer += $amt;
                            elseif ($pmCat === 'edc')
                                $edc += $amt;
                        }
                    }
                } elseif ($trx->payment_method_id) {
                    $pm = $paymentMethods->get($trx->payment_method_id);
                    $pmCat = strtolower($pm->category ?? '');
                    if ($pmCat === 'cash')
                        $cash = $finalPrice;
                    elseif ($pmCat === 'transfer')
                        $transfer = $finalPrice;
                    elseif ($pmCat === 'edc')
                        $edc = $finalPrice;
                }

                $outletName = '-';
                $oId = $trx->branch_id;
                $osId = $trx->online_shop_id;
                $wId = $trx->warehouse_id;
                if ($oId && isset($branches[$oId])) {
                    $outletName = $branches[$oId]->name;
                } elseif ($osId && isset($onlineShops[$osId])) {
                    $outletName = $onlineShops[$osId]->name;
                } elseif ($wId && isset($warehouses[$wId])) {
                    $outletName = $warehouses[$wId]->name;
                } else {
                    $u = $trx->inventoryUser ?? $trx->user;
                    if ($u) {
                        if ($u->branch_id && isset($branches[$u->branch_id]))
                            $outletName = $branches[$u->branch_id]->name;
                        elseif ($u->online_shop_id && isset($onlineShops[$u->online_shop_id]))
                            $outletName = $onlineShops[$u->online_shop_id]->name;
                    }
                }

                foreach ($details as &$d) {
                    $d['name'] = str_ireplace('PSTORE UNIT', '', $d['name']);
                    $d['name'] = preg_replace('/^\s*-\s*/', '', $d['name']);
                    $d['name'] = trim($d['name']);
                }
                unset($d);

                $displayNotes = $trx->notes;
                if ($catLower === 'penjualan_online_toko') {
                    $locParts = array_filter([$trx->shopee_city, $trx->shopee_province]);
                    $locStr = !empty($locParts) ? implode(', ', $locParts) : null;
                    if ($locStr) {
                        if (!$displayNotes) {
                            $displayNotes = $locStr;
                        } elseif (!str_contains($displayNotes, $trx->shopee_city ?? '---') && !str_contains($displayNotes, $trx->shopee_province ?? '---')) {
                            $displayNotes = $locStr . ' | ' . $displayNotes;
                        }
                    }
                }

                return [
                    'id' => $trx->id,
                    'date' => $trx->created_at?->toDateTimeString() ?? '-',
                    'updated_at' => ($trx->category === 'cancel_penjualan' && $trx->cancelled_at) ? $trx->cancelled_at->toDateTimeString() : $trx->updated_at?->toDateTimeString(),
                    'order_no' => $trx->receipt_id,
                    'customer_name' => $trx->customer_name ?? $trx->receiver_name ?? '-',
                    'customer_phone' => $trx->customer_wa ?? '-',
                    'branch' => ($trx->branch_id ? $branches->get($trx->branch_id) : null)
                        ?? ($trx->inventoryUser?->branch_id ? $branches->get($trx->inventoryUser->branch_id) : null)
                        ?? ($trx->user?->branch_id ? $branches->get($trx->user->branch_id) : null),
                    'online_shop' => ($trx->online_shop_id ? $onlineShops->get($trx->online_shop_id) : null)
                        ?? ($trx->inventoryUser?->online_shop_id ? $onlineShops->get($trx->inventoryUser->online_shop_id) : null)
                        ?? ($trx->user?->online_shop_id ? $onlineShops->get($trx->user->online_shop_id) : null),
                    'outlet_name' => $outletName,
                    'cash' => $cash,
                    'transfer' => $transfer,
                    'edc' => $edc,
                    'category' => $trx->category,
                    'sales_name' => $trx->sales_account ?? ($trx->inventoryUser?->name) ?? '-',
                    'cancelled_by_name' => $trx->cancelledByUser?->name,
                    'cancel_reason' => $trx->cancel_reason,
                    'qty' => $totalQty,
                    'items' => $details,
                    'product_names' => collect($details)->pluck('name')->unique()->implode(', ') ?: '-',
                    'imeis' => collect($details)->pluck('imei')->filter(fn($i) => $i !== '-')->unique()->implode(', ') ?: '-',
                    'distributor_name' => collect($details)->pluck('distributor_name')->unique()->implode(', ') ?: '-',
                    'grand_total' => $finalPrice,
                    'selling_price' => $finalPrice,
                    'total_discount' => (float) $trx->total_discount,
                    'global_discount_value' => (float) $trx->global_discount_value,
                    'original_price' => (float) ($priceOut + $trx->total_discount),
                    'is_bundle' => (bool) $trx->is_bundle,
                    'bundle_description' => $trx->bundle_description,
                    'payment_method_name' => $finalPaymentMethods,
                    'split_payments_data' => $detailedSplitPayments,
                    'status' => ($catLower === 'penjualan_store' || $catLower === 'penjualan_offline' || $catLower === 'penjualan_online_toko' || $catLower === 'tukar_tambah' || $catLower === 'downgrade') ? 'Lunas' : (in_array($catLower, ['refund', 'angkat_barang']) ? 'Belum Lunas' : ($trx->status ?? 'Lunas')),
                    'notes' => $displayNotes,
                    'shopee_province' => $trx->shopee_province,
                    'shopee_city' => $trx->shopee_city,
                    'province' => $trx->shopee_province,
                    'city' => $trx->shopee_city,
                    'audit_score' => $trx->audit_score,
                    'latest_auditor_name' => $trx->latest_auditor_name,
                    'audited_at' => $trx->audited_at,
                    'proof_images' => (function() use ($trx, $exchangeInfo, $catLower) {
                        if ($catLower === 'penjualan_online_toko') {
                            $list = collect([
                                $trx->photo_resi ?: $trx->proof_image,
                                $trx->payment_proof_image,
                                $trx->photo_unit,
                            ]);
                            return $list->filter()->unique()->map(fn($path) => str_starts_with($path, 'http') ? $path : asset('storage/' . $path))->values()->toArray();
                        }

                        $list = collect([
                            $trx->photo_resi,
                            $trx->payment_proof_image,
                            $trx->photo_unit,
                            $trx->proof_image,
                            $exchangeInfo->photo_unit ?? null,
                            $exchangeInfo->photo_customer ?? null
                        ]);
                        if (is_array($trx->payment_proof_images)) {
                            $list = $list->merge($trx->payment_proof_images);
                        }
                        return $list->filter()->unique()->map(fn($path) => str_starts_with($path, 'http') ? $path : asset('storage/' . $path))->values()->toArray();
                    })(),
                    'proof_image' => $trx->proof_image
                        ? (str_starts_with($trx->proof_image, 'http') ? $trx->proof_image : asset('storage/' . $trx->proof_image))
                        : ($exchangeInfo && $exchangeInfo->photo_unit
                            ? (str_starts_with($exchangeInfo->photo_unit, 'http') ? $exchangeInfo->photo_unit : asset('storage/' . $exchangeInfo->photo_unit))
                            : null),
                    'photo_resi' => $trx->photo_resi
                        ? (str_starts_with($trx->photo_resi, 'http') ? $trx->photo_resi : asset('storage/' . $trx->photo_resi))
                        : null,
                    'photo_unit' => $trx->photo_unit
                        ? (str_starts_with($trx->photo_unit, 'http') ? $trx->photo_unit : asset('storage/' . $trx->photo_unit))
                        : null,
                    'payment_proof_image' => $trx->payment_proof_image
                        ? (str_starts_with($trx->payment_proof_image, 'http') ? $trx->payment_proof_image : asset('storage/' . $trx->payment_proof_image))
                        : null,
                    'payment_proof_images' => $trx->payment_proof_images ? collect($trx->payment_proof_images)->map(fn($img) => str_starts_with($img, 'http') ? $img : asset('storage/' . $img))->toArray() : [],
                    // Specialized Pricing for UI columns if needed
                    'price_out' => $exchangeInfo ? $priceOut : null,
                    'price_in' => $exchangeInfo ? (float) ($exchangeInfo->incoming_cost_price ?? 0) : null,
                    'price_diff' => $finalPrice,
                ];
            });

            $formattedBrandSales = collect($brandSalesRaw['hp'])->map(fn($i) => [...(array) $i, 'is_hp' => true])->concat(collect($brandSalesRaw['nhp'])->map(fn($i) => [...(array) $i, 'condition' => '-', 'storage' => '-', 'distributor' => '-', 'is_hp' => false]))->toArray();

            \Log::info('audit.sales.perf', [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'lite' => $isLite,
                'period' => $request->query('period'),
                'page' => $request->query('page', 1),
                'duration_ms' => round((microtime(true) - $__perfStart) * 1000, 2),
                'peak_memory_mb' => round(memory_get_peak_usage(false) / 1048576, 2),
                'peak_memory_real_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            ]);

            return response()->json([
                'daily_sales' => ['data' => $dailySales, 'current_page' => $paginatedSales->currentPage(), 'last_page' => $paginatedSales->lastPage(), 'per_page' => $paginatedSales->perPage(), 'total' => $paginatedSales->total()],
                'brand_sales' => $formattedBrandSales,
                'type_sales' => $typeStatsRaw,
                'condition_sales' => $conditionStatsRaw,
                'distributor_sales' => $distributorStatsRaw,
                'cs_sales' => $csSalesRaw,
                'daily_history' => $dailyHistoryRaw,
                'report_summary' => $reportSummary,
                'filter_options' => ['products' => $soldProducts, 'distributors' => $soldDistributors]
            ]);
        } catch (\Throwable $e) {
            error_log("Global Sales Error: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine());
            return response()->json([
                'error' => 'Internal Server Error',
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => config('app.debug') ? $e->getTraceAsString() : null
            ], 500);
        }
    }

    public function downloadProof(Request $request)
    {
        $url = $request->url;
        if (!$url)
            return response()->json(['message' => 'URL is required'], 400);

        // Convert URL to local path relative to storage/app/public
        $baseUrl = asset('storage/');
        $path = str_replace($baseUrl . '/', '', $url);

        if ($path === $url) {
            $path = str_replace($baseUrl, '', $url);
        }

        if (str_contains($path, '..')) {
            return response()->json(['message' => 'Invalid path'], 403);
        }

        if (!Storage::disk('public')->exists($path)) {
            return response()->json(['message' => 'File not found in storage: ' . $path], 404);
        }

        /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
        $disk = Storage::disk('public');
        return $disk->download($path);
    }

    public function inventory(Request $request)
    {
        $user = $request->user();
        $branchIds = $user->getAccessibleBranchIds();
        $onlineShopIds = $user->getAccessibleOnlineShopIds();
        $warehouseIds = $user->getAccessibleWarehouseIds();
        $distributorIds = $user->getAccessibleDistributorIds();

        if (empty($branchIds) && empty($onlineShopIds) && empty($warehouseIds) && empty($distributorIds)) {
            return response()->json([
                'stock' => 0,
                'stock_hp' => 0,
                'stock_non_hp' => 0,
                'in' => 0,
                'in_hp' => 0,
                'in_non_hp' => 0,
                'out' => 0,
                'out_hp' => 0,
                'out_non_hp' => 0,
            ]);
        }

        $requestedBranchId = $request->branch_id;
        $requestedOnlineShopId = $request->online_shop_id;
        $requestedWarehouseId = $request->warehouse_id;
        $requestedDistributorId = $request->distributor_id;

        // Fallback: If ID is not numeric, it might be a name
        if ($requestedBranchId && !is_numeric($requestedBranchId)) {
            $foundBranch = Branch::where('name', 'ilike', '%' . $requestedBranchId . '%')->first();
            $requestedBranchId = $foundBranch ? $foundBranch->id : null;
        }
        if ($requestedOnlineShopId && !is_numeric($requestedOnlineShopId)) {
            $foundOs = OnlineShop::where('name', 'ilike', '%' . $requestedOnlineShopId . '%')->first();
            $requestedOnlineShopId = $foundOs ? $foundOs->id : null;
        }
        if ($requestedWarehouseId && !is_numeric($requestedWarehouseId)) {
            $foundW = Warehouse::where('name', 'ilike', '%' . $requestedWarehouseId . '%')->first();
            $requestedWarehouseId = $foundW ? $foundW->id : null;
        }
        if ($requestedDistributorId && !is_numeric($requestedDistributorId)) {
            $foundD = Distributor::where('name', 'ilike', '%' . $requestedDistributorId . '%')->first();
            $requestedDistributorId = $foundD ? $foundD->id : null;
        }

        // Filter assignments based on request
        if ($requestedBranchId) {
            $branchIds = (empty($branchIds) || in_array($requestedBranchId, $branchIds)) ? [$requestedBranchId] : [];
            $onlineShopIds = [];
            $warehouseIds = [];
            $distributorIds = [];
        } elseif ($requestedOnlineShopId) {
            $onlineShopIds = (empty($onlineShopIds) || in_array($requestedOnlineShopId, $onlineShopIds)) ? [$requestedOnlineShopId] : [];
            $branchIds = [];
            $warehouseIds = [];
            $distributorIds = [];
        } elseif ($requestedWarehouseId) {
            $warehouseIds = (empty($warehouseIds) || in_array($requestedWarehouseId, $warehouseIds)) ? [$requestedWarehouseId] : [];
            $branchIds = [];
            $onlineShopIds = [];
            $distributorIds = [];
        } elseif ($requestedDistributorId) {
            $distributorIds = (empty($distributorIds) || in_array($requestedDistributorId, $distributorIds)) ? [$requestedDistributorId] : [];
            $branchIds = [];
            $onlineShopIds = [];
            $warehouseIds = [];
        }

        if (empty($branchIds) && empty($onlineShopIds) && empty($warehouseIds) && empty($distributorIds)) {
            return response()->json([
                'stock' => 0,
                'stock_hp' => 0,
                'stock_non_hp' => 0,
                'in' => 0,
                'in_hp' => 0,
                'in_non_hp' => 0,
                'out' => 0,
                'out_hp' => 0,
                'out_non_hp' => 0,
            ]);
        }

        // Use Octane to run independent counts in parallel for sub-100ms response
        // Extract IDs for serialization-friendly capture in closures
        $bIds = $branchIds;
        $osIds = $onlineShopIds;
        $wIds = $warehouseIds;
        $dIds = $distributorIds;

        [$hpStock, $nonHpStock, $inHp, $inNonHp, $outHp, $outNonHp] = Octane::concurrently([
            // 1. Current HP Stock
            fn() => ProductDetail::where('status', 'available')
                ->where(function ($q) use ($bIds, $osIds, $wIds, $dIds) {
                    if (!empty($bIds))
                        $q->orWhere(fn($s) => $s->where('placement_type', 'branch')->whereIn('placement_id', $bIds));
                    if (!empty($osIds))
                        $q->orWhere(fn($s) => $s->where('placement_type', 'online_shop')->whereIn('placement_id', $osIds));
                    if (!empty($wIds))
                        $q->orWhere(fn($s) => $s->where('placement_type', 'warehouse')->whereIn('placement_id', $wIds));
                    if (!empty($dIds))
                        $q->orWhere(fn($s) => $s->where('placement_type', 'distributor')->whereIn('placement_id', $dIds));
                })->count(),

            // 2. Current Non-HP Stock
            fn() => (int) Inventory::where(function ($q) use ($bIds, $osIds, $wIds, $dIds) {
                if (!empty($bIds))
                    $q->orWhere(fn($s) => $s->where('placement_type', 'branch')->whereIn('placement_id', $bIds));
                if (!empty($osIds))
                    $q->orWhere(fn($s) => $s->where('placement_type', 'online_shop')->whereIn('placement_id', $osIds));
                if (!empty($wIds))
                    $q->orWhere(fn($s) => $s->where('placement_type', 'warehouse')->whereIn('placement_id', $wIds));
                if (!empty($dIds))
                    $q->orWhere(fn($s) => $s->where('placement_type', 'distributor')->whereIn('placement_id', $dIds));
            })->sum('quantity'),

            // 3. Stock In HP (This Month)
            fn() => DB::table('stock_out_items')->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')
                ->where('stock_outs.status', 'received')->whereMonth('stock_outs.reporting_date', now()->month)->whereYear('stock_outs.reporting_date', now()->year)
                ->where(function ($q) use ($bIds, $osIds, $wIds, $dIds) {
                    if (!empty($bIds))
                        $q->orWhere(fn($s) => $s->where('stock_outs.destination_type', 'branch')->whereIn('stock_outs.destination_id', $bIds));
                    if (!empty($osIds))
                        $q->orWhere(fn($s) => $s->where('stock_outs.destination_type', 'online_shop')->whereIn('stock_outs.destination_id', $osIds));
                    if (!empty($wIds))
                        $q->orWhere(fn($s) => $s->where('stock_outs.destination_type', 'warehouse')->whereIn('stock_outs.destination_id', $wIds));
                    if (!empty($dIds))
                        $q->orWhere(fn($s) => $s->where('stock_outs.destination_type', 'distributor')->whereIn('stock_outs.destination_id', $dIds));
                })->count(),

            // 4. Stock In Non-HP (This Month)
            fn() => (int) DB::table('stock_out_non_hp_items')->join('stock_outs', 'stock_out_non_hp_items.stock_out_id', '=', 'stock_outs.id')
                ->where('stock_outs.status', 'received')->whereMonth('stock_outs.reporting_date', now()->month)->whereYear('stock_outs.reporting_date', now()->year)
                ->where(function ($q) use ($bIds, $osIds, $wIds, $dIds) {
                    if (!empty($bIds))
                        $q->orWhere(fn($s) => $s->where('stock_outs.destination_type', 'branch')->whereIn('stock_outs.destination_id', $bIds));
                    if (!empty($osIds))
                        $q->orWhere(fn($s) => $s->where('stock_outs.destination_type', 'online_shop')->whereIn('stock_outs.destination_id', $osIds));
                    if (!empty($wIds))
                        $q->orWhere(fn($s) => $s->where('stock_outs.destination_type', 'warehouse')->whereIn('stock_outs.destination_id', $wIds));
                    if (!empty($dIds))
                        $q->orWhere(fn($s) => $s->where('stock_outs.destination_type', 'distributor')->whereIn('stock_outs.destination_id', $dIds));
                })->sum('quantity'),

            // 5. Stock Out HP (This Month)
            fn() => DB::table('stock_out_items')->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')->join('users', 'stock_outs.user_id', '=', 'users.id')
                ->whereMonth('stock_outs.reporting_date', now()->month)->whereYear('stock_outs.reporting_date', now()->year)
                ->where(function ($q) use ($bIds, $osIds, $wIds, $dIds) {
                    if (!empty($bIds)) {
                        $q->orWhereIn('stock_outs.branch_id', $bIds)
                            ->orWhereIn('users.branch_id', $bIds);
                    }
                    if (!empty($osIds)) {
                        $q->orWhereIn('stock_outs.online_shop_id', $osIds)
                            ->orWhereIn('users.online_shop_id', $osIds);
                    }
                    if (!empty($wIds)) {
                        $q->orWhereIn('stock_outs.warehouse_id', $wIds)
                            ->orWhereIn('users.warehouse_id', $wIds);
                    }
                    if (!empty($dIds)) {
                        $q->orWhereIn('users.distributor_id', $dIds);
                    }
                })->count(),

            // 6. Stock Out Non-HP (This Month)
            fn() => (int) DB::table('stock_out_non_hp_items')->join('stock_outs', 'stock_out_non_hp_items.stock_out_id', '=', 'stock_outs.id')->join('users', 'stock_outs.user_id', '=', 'users.id')
                ->whereMonth('stock_outs.reporting_date', now()->month)->whereYear('stock_outs.reporting_date', now()->year)
                ->where(function ($q) use ($bIds, $osIds, $wIds, $dIds) {
                    if (!empty($bIds)) {
                        $q->orWhereIn('stock_outs.branch_id', $bIds)
                            ->orWhereIn('users.branch_id', $bIds);
                    }
                    if (!empty($osIds)) {
                        $q->orWhereIn('stock_outs.online_shop_id', $osIds)
                            ->orWhereIn('users.online_shop_id', $osIds);
                    }
                    if (!empty($wIds)) {
                        $q->orWhereIn('stock_outs.warehouse_id', $wIds)
                            ->orWhereIn('users.warehouse_id', $wIds);
                    }
                    if (!empty($dIds)) {
                        $q->orWhereIn('users.distributor_id', $dIds);
                    }
                })->sum('quantity'),
        ]);

        return response()->json([
            'stock' => $hpStock + $nonHpStock,
            'stock_hp' => $hpStock,
            'stock_non_hp' => $nonHpStock,
            'in' => $inHp + $inNonHp,
            'in_hp' => $inHp,
            'in_non_hp' => (int) $inNonHp,
            'out' => $outHp + $outNonHp,
            'out_hp' => $outHp,
            'out_non_hp' => (int) $outNonHp
        ]);
        ;
    }

    /**
     * Track Item by IMEI/SKU
     */
    public function track(Request $request)
    {
        $search = $request->query('q');
        if (!$search)
            return response()->json([]);

        // Search ProductDetails (HP)
        $items = ProductDetail::with(['product'])
            ->where('imei', 'like', "%$search%")
            ->take(20)
            ->get()
            ->map(function ($item) {
                $loc = '-';
                if ($item->placement_type === 'branch') {
                    $loc = \App\Models\Branch::find($item->placement_id)?->name ?? 'Branch ' . $item->placement_id;
                } elseif ($item->placement_type === 'warehouse') {
                    $loc = \App\Models\Warehouse::find($item->placement_id)?->name ?? 'Gudang ' . $item->placement_id;
                } elseif ($item->placement_type === 'online_shop') {
                    $loc = \App\Models\OnlineShop::find($item->placement_id)?->name ?? 'Online Shop ' . $item->placement_id;
                }

                return [
                    'id' => $item->id,
                    'name' => $item->product->name ?? '-',
                    'imei' => $item->imei,
                    'status' => $item->status,
                    'location' => $loc,
                    'type' => 'HP'
                ];
            });

        return response()->json($items);
    }

    public function analysis(Request $request)
    {
        $user = $request->user();
        $branchIds = $user->getAccessibleBranchIds();
        $onlineShopIds = $user->getAccessibleOnlineShopIds();
        $warehouseIds = $user->getAccessibleWarehouseIds();
        $distributorIds = $user->getAccessibleDistributorIds();

        if (empty($branchIds) && empty($onlineShopIds) && empty($warehouseIds) && empty($distributorIds)) {
            return response()->json([
                'profit_trend' => [],
                'sales_breakdown' => [],
                'summary' => [
                    'total_profit' => 0,
                    'total_revenue' => 0,
                    'total_items' => 0
                ]
            ]);
        }

        $logicalNow = now()->hour < 5 ? now()->subDay() : now();
        $year = $request->year ?? $logicalNow->format('Y');
        $month = $request->month; // Optional

        // Role-based Date Restriction
        if (!$user->hasRole(['audit', 'super_admin', 'admin_produk', 'leader', 'owner', 'analist'])) {
            $currentYear = $logicalNow->format('Y');
            $currentMonth = (int) $logicalNow->format('n');
            $prevMonth = $currentMonth === 1 ? 12 : $currentMonth - 1;
            // If restricted and restricted to current year, prevMonthYear must also be restricted to current year
            // But if it's January, then last month was last year.
            // Following 'only current year' literally:
            $prevMonthYear = $currentMonth === 1 ? $currentYear : $currentYear;

            // Enforce current year
            $year = $currentYear;

            // Enforce this month or last month
            if ($month) {
                $month = (int) $month;
                if ($month !== $currentMonth && ($month !== $prevMonth || $year !== $prevMonthYear)) {
                    $month = $currentMonth;
                }
            }
        }

        // Base Query Categories
        $salesCategories = ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko'];

        $requestedBranchId = $request->branch_id;
        $requestedOnlineShopId = $request->online_shop_id;
        $requestedWarehouseId = $request->warehouse_id;
        $requestedDistributorId = $request->distributor_id;

        // Fallback: If ID is not numeric, it might be a name
        if ($requestedBranchId && !is_numeric($requestedBranchId)) {
            $foundBranch = Branch::where('name', 'ilike', '%' . $requestedBranchId . '%')->first();
            $requestedBranchId = $foundBranch ? $foundBranch->id : null;
        }
        if ($requestedOnlineShopId && !is_numeric($requestedOnlineShopId)) {
            $foundOs = OnlineShop::where('name', 'ilike', '%' . $requestedOnlineShopId . '%')->first();
            $requestedOnlineShopId = $foundOs ? $foundOs->id : null;
        }
        if ($requestedWarehouseId && !is_numeric($requestedWarehouseId)) {
            $foundW = Warehouse::where('name', 'ilike', '%' . $requestedWarehouseId . '%')->first();
            $requestedWarehouseId = $foundW ? $foundW->id : null;
        }
        if ($requestedDistributorId && !is_numeric($requestedDistributorId)) {
            $foundD = Distributor::where('name', 'ilike', '%' . $requestedDistributorId . '%')->first();
            $requestedDistributorId = $foundD ? $foundD->id : null;
        }

        // Optimized Aggregation using SQL and Octane Concurrency
        [$summaryRaw, $trendRaw, $breakdownRaw] = Octane::concurrently([
            // 1. Summary Stats
            fn() => StockOut::whereIn('category', $salesCategories)->whereYear('reporting_date', $year)
                ->when($month, fn($q) => $q->whereMonth('reporting_date', $month))
                ->when($request->date, fn($q) => $q->where('reporting_date', $request->date))
                ->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                    if ($requestedBranchId) {
                        $q->where('stock_outs.branch_id', $requestedBranchId)
                            ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.branch_id')->whereHas('user', fn($uq) => $uq->where('branch_id', $requestedBranchId)));
                    } elseif ($requestedOnlineShopId) {
                        $q->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                            ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.online_shop_id')->whereHas('user', fn($uq) => $uq->where('online_shop_id', $requestedOnlineShopId)));
                    } elseif ($requestedWarehouseId) {
                        $q->where('stock_outs.warehouse_id', $requestedWarehouseId)
                            ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.warehouse_id')->whereHas('user', fn($uq) => $uq->where('warehouse_id', $requestedWarehouseId)));
                    } elseif ($requestedDistributorId) {
                        $q->whereHas('user', fn($uq) => $uq->where('distributor_id', $requestedDistributorId));
                    } else {
                        $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                            if (!empty($branchIds)) {
                                $sub->orWhereIn('stock_outs.branch_id', $branchIds)
                                    ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.branch_id')->whereHas('user', fn($uq) => $uq->whereIn('branch_id', $branchIds)));
                            }
                            if (!empty($onlineShopIds)) {
                                $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds)
                                    ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.online_shop_id')->whereHas('user', fn($uq) => $uq->whereIn('online_shop_id', $onlineShopIds)));
                            }
                            if (!empty($warehouseIds)) {
                                $sub->orWhereIn('stock_outs.warehouse_id', $warehouseIds)
                                    ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.warehouse_id')->whereHas('user', fn($uq) => $uq->whereIn('warehouse_id', $warehouseIds)));
                            }
                            if (!empty($distributorIds)) {
                                $sub->orWhereHas('user', fn($uq) => $uq->whereIn('distributor_id', $distributorIds));
                            }
                        });
                    }
                })->selectRaw('SUM(selling_price) as revenue, COUNT(*) as trx_count')->first(),

            // 2. Daily Trend
            fn() => StockOut::whereIn('category', $salesCategories)->whereYear('reporting_date', $year)
                ->when($month, fn($q) => $q->whereMonth('reporting_date', $month))
                ->when($request->date, fn($q) => $q->where('reporting_date', $request->date))
                ->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                    if ($requestedBranchId) {
                        $q->where('stock_outs.branch_id', $requestedBranchId)
                            ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.branch_id')->whereHas('user', fn($uq) => $uq->where('branch_id', $requestedBranchId)));
                    } elseif ($requestedOnlineShopId) {
                        $q->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                            ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.online_shop_id')->whereHas('user', fn($uq) => $uq->where('online_shop_id', $requestedOnlineShopId)));
                    } elseif ($requestedWarehouseId) {
                        $q->where('stock_outs.warehouse_id', $requestedWarehouseId)
                            ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.warehouse_id')->whereHas('user', fn($uq) => $uq->where('warehouse_id', $requestedWarehouseId)));
                    } elseif ($requestedDistributorId) {
                        $q->whereHas('user', fn($uq) => $uq->where('distributor_id', $requestedDistributorId));
                    } else {
                        $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                            if (!empty($branchIds)) {
                                $sub->orWhereIn('stock_outs.branch_id', $branchIds)
                                    ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.branch_id')->whereHas('user', fn($uq) => $uq->whereIn('branch_id', $branchIds)));
                            }
                            if (!empty($onlineShopIds)) {
                                $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds)
                                    ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.online_shop_id')->whereHas('user', fn($uq) => $uq->whereIn('online_shop_id', $onlineShopIds)));
                            }
                            if (!empty($warehouseIds)) {
                                $sub->orWhereIn('stock_outs.warehouse_id', $warehouseIds)
                                    ->orWhere(fn($fallback) => $fallback->whereNull('stock_outs.warehouse_id')->whereHas('user', fn($uq) => $uq->whereIn('warehouse_id', $warehouseIds)));
                            }
                            if (!empty($distributorIds)) {
                                $sub->orWhereHas('user', fn($uq) => $uq->whereIn('distributor_id', $distributorIds));
                            }
                        });
                    }
                })->groupBy('reporting_date')->select('reporting_date', DB::raw('SUM(selling_price) as revenue'))->get(),

            // 3. User Breakdown
            fn() => StockOut::whereIn('category', $salesCategories)->whereYear('reporting_date', $year)
                ->when($month, fn($q) => $q->whereMonth('reporting_date', $month))
                ->when($request->date, fn($q) => $q->where('reporting_date', $request->date))
                ->join('users', 'stock_outs.user_id', '=', 'users.id')
                ->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                    if ($requestedBranchId) {
                        $sub->where(function ($q) use ($requestedBranchId) {
                            $q->where('stock_outs.branch_id', $requestedBranchId)
                              ->orWhere(fn($fq) => $fq->whereNull('stock_outs.branch_id')->where('users.branch_id', $requestedBranchId));
                        });
                    } elseif ($requestedOnlineShopId) {
                        $sub->where(function ($q) use ($requestedOnlineShopId) {
                            $q->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                              ->orWhere(fn($fq) => $fq->whereNull('stock_outs.online_shop_id')->where('users.online_shop_id', $requestedOnlineShopId));
                        });
                    } elseif ($requestedWarehouseId) {
                        $sub->where(function ($q) use ($requestedWarehouseId) {
                            $q->where('stock_outs.warehouse_id', $requestedWarehouseId)
                              ->orWhere(fn($fq) => $fq->whereNull('stock_outs.warehouse_id')->where('users.warehouse_id', $requestedWarehouseId));
                        });
                    } elseif ($requestedDistributorId) {
                        $sub->where('users.distributor_id', $requestedDistributorId);
                    } else {
                        if (!empty($branchIds)) {
                            $sub->orWhere(function ($q) use ($branchIds) {
                                $q->whereIn('stock_outs.branch_id', $branchIds)
                                  ->orWhere(fn($fq) => $fq->whereNull('stock_outs.branch_id')->whereIn('users.branch_id', $branchIds));
                            });
                        }
                        if (!empty($onlineShopIds)) {
                            $sub->orWhere(function ($q) use ($onlineShopIds) {
                                $q->whereIn('stock_outs.online_shop_id', $onlineShopIds)
                                  ->orWhere(fn($fq) => $fq->whereNull('stock_outs.online_shop_id')->whereIn('users.online_shop_id', $onlineShopIds));
                            });
                        }
                        if (!empty($warehouseIds)) {
                            $sub->orWhere(function ($q) use ($warehouseIds) {
                                $q->whereIn('stock_outs.warehouse_id', $warehouseIds)
                                  ->orWhere(fn($fq) => $fq->whereNull('stock_outs.warehouse_id')->whereIn('users.warehouse_id', $warehouseIds));
                            });
                        }
                        if (!empty($distributorIds)) {
                            $sub->orWhereIn('users.distributor_id', $distributorIds);
                        }
                    }
                })->groupBy('users.id', 'users.name', 'users.full_name')
                ->select('users.name', 'users.full_name as full_name', DB::raw('SUM(selling_price) as revenue'), DB::raw('COUNT(*) as count'))
                ->get(),
        ]);
        ;

        return response()->json([
            'summary' => [
                'total_revenue' => (float) $summaryRaw->revenue,
                'total_items' => (int) $summaryRaw->trx_count, // Fallback to trx count for simplicity in aggregate
            ],
            'profit_trend' => $trendRaw->map(fn($t) => ['date' => $t->reporting_date, 'revenue' => (float) $t->revenue]),
            'sales_breakdown' => $breakdownRaw->map(fn($b) => ['name' => $b->full_name ?: $b->name, 'revenue' => (float) $b->revenue, 'items' => $b->count]),
        ]);
        ;
    }

    /**
     * Get audit checklist questions + existing answers for a stock_out.
     * Merges answered questions (with snapshotted content) + current unanswered questions.
     */
    public function getChecklist($stockOutId)
    {
        $stockOut = StockOut::findOrFail($stockOutId);
        $category = $stockOut->category;

        // Contextual Mapping: If we are auditing a received transfer, use the "In" category questions
        if ($category === 'pindah_cabang' && $stockOut->status === 'received') {
            $category = 'pindah_cabang_masuk';
        } elseif ($category === 'Barang Masuk Inventory') {
            $category = 'barang_masuk';
        }

        $date = $stockOut->reporting_date ? \Carbon\Carbon::parse($stockOut->reporting_date) : \Carbon\Carbon::parse($stockOut->created_at);
        if (!$stockOut->reporting_date && $date->hour < 5) {
            $date->subDay();
        }
        $txDateTime = $date->startOfDay()->addDay()->addHours(5)->subSecond();

        // Get questions that were active at the time of the transaction
        $currentQuestions = Question::withTrashed()
            ->where('category', $category)
            ->where('created_at', '<=', $txDateTime)
            ->where(function ($q) use ($txDateTime) {
                $q->whereNull('deleted_at')
                    ->orWhere('deleted_at', '>', $txDateTime);
            })
            ->orderBy('id')
            ->get();
        $currentQuestionIds = $currentQuestions->pluck('id')->toArray();

        // Get existing answers for this transaction with auditor
        $existingAnswers = AuditAnswer::with('auditor')->where('stock_out_id', $stockOutId)->get();

        $checklist = collect();
        $answeredQuestionIds = [];

        // 1. Add previously answered questions (use snapshotted content if available)
        foreach ($existingAnswers as $ans) {
            $answeredQuestionIds[] = $ans->question_id;
            $auditor = $ans->auditor;
            $ansAuditorName = $auditor ? ($auditor->name ?? $auditor->full_name ?? $auditor->username) : null;
            $checklist->push([
                'question_id' => $ans->question_id,
                'content' => $ans->question_content ?? optional(Question::find($ans->question_id))->content ?? 'Pertanyaan dihapus',
                'answer' => (bool) $ans->answer,
                'notes' => $ans->notes,
                'answered_at' => $ans->updated_at?->toDateTimeString(),
                'auditor_name' => $ansAuditorName,
                'is_deleted' => $ans->question_id === null || !in_array($ans->question_id, $currentQuestionIds),
            ]);
        }

        // 2. Add current questions that haven't been answered yet,
        //    OR that were answered but the content has since been edited (new version = new question)
        foreach ($currentQuestions as $q) {
            if (!in_array($q->id, $answeredQuestionIds)) {
                // Never answered — add as new
                $checklist->push([
                    'question_id' => $q->id,
                    'content' => $q->content,
                    'answer' => null,
                    'notes' => null,
                    'answered_at' => null,
                    'auditor_name' => null,
                    'is_deleted' => false,
                ]);
            } else {
                // Was answered — check if the question text was edited since the answer
                $existingAns = $existingAnswers->firstWhere('question_id', $q->id);
                if ($existingAns && $existingAns->question_content && $existingAns->question_content !== $q->content) {
                    // Question was edited: mark old answer as 'is_deleted' (old version) and add new version
                    $checklist->push([
                        'question_id' => $q->id,
                        'content' => $q->content,
                        'answer' => null,
                        'notes' => null,
                        'answered_at' => null,
                        'auditor_name' => null,
                        'is_deleted' => false,
                    ]);
                    // Mark the old answered version as edited
                    $checklist->transform(function ($item) use ($q, $existingAns) {
                        if ($item['question_id'] === $q->id && $item['content'] === $existingAns->question_content && $item['answer'] !== null) {
                            $item['is_deleted'] = true;
                        }
                        return $item;
                    });
                }
            }
        }

        $answeredCount = $existingAnswers->count();
        $yesCount = $existingAnswers->where('answer', true)->count();
        $totalQuestions = $checklist->count();
        
        // Ambil audit terakhir saja (misal audit 1 udah, lalu audit 2 baru, yang ditampilkan audit 2)
        $latestAnswer = $existingAnswers->sortByDesc('updated_at')->first();
        $latestAuditor = $latestAnswer?->auditor;
        $latestAuditorName = $latestAuditor ? ($latestAuditor->name ?? $latestAuditor->full_name ?? $latestAuditor->username) : null;
        $latestAuditedAt = $latestAnswer?->updated_at ? \Carbon\Carbon::parse($latestAnswer->updated_at)->toDateTimeString() : null;

        // Sort by question_id so the order stays consistent before and after answering
        $checklist = $checklist->sortBy('question_id')->values();

        return response()->json([
            'stock_out_id' => (int) $stockOutId,
            'category' => $category,
            'questions' => $checklist,
            'total' => $totalQuestions,
            'answered' => $answeredCount,
            'yes_count' => $yesCount,
            'score' => $totalQuestions > 0 ? round(($yesCount / $totalQuestions) * 100) : 0,
            'audited_at' => $latestAuditedAt,
            'auditor_name' => $latestAuditorName,
            'audited_by' => $latestAuditorName,
            'notes' => $stockOut->notes,
            'stock_out_notes' => $stockOut->notes,
            'customer_name' => $stockOut->customer_name ?? $stockOut->receiver_name ?? '-',
            'receipt_id' => $stockOut->receipt_id,
        ]);
    }

    /**
     * Save/update audit checklist answers with notes and question content snapshot.
     */
    public function saveChecklist(Request $request, $stockOutId)
    {
        $stockOut = StockOut::findOrFail($stockOutId);
        $user = $request->user();

        $request->validate([
            'answers' => 'required|array',
            'answers.*.question_id' => 'required|integer',
            'answers.*.answer' => 'required|boolean',
            'answers.*.notes' => 'nullable|string|max:1000',
            'answers.*.content' => 'nullable|string',
        ]);

        foreach ($request->answers as $item) {
            $question = Question::find($item['question_id']);
            $content = $item['content'] ?? ($question ? $question->content : null);

            AuditAnswer::updateOrCreate(
                [
                    'stock_out_id' => $stockOutId,
                    'question_id' => $item['question_id'],
                ],
                [
                    'answer' => $item['answer'],
                    'auditor_id' => $user->id,
                    'question_content' => $content,
                    'notes' => $item['notes'] ?? null,
                ]
            );
        }

        // Return updated score and latest auditor
        $allAnswers = AuditAnswer::with('auditor')->where('stock_out_id', $stockOutId)->get();
        $totalQuestions = $allAnswers->count();
        $yesCount = $allAnswers->where('answer', true)->count();
        $score = $totalQuestions > 0 ? round(($yesCount / $totalQuestions) * 100) : 0;
        $latestAnswer = $allAnswers->sortByDesc('updated_at')->first();
        $latestAuditor = $latestAnswer?->auditor ?? $user;
        $latestAuditorName = $latestAuditor ? ($latestAuditor->name ?? $latestAuditor->full_name ?? $latestAuditor->username) : null;
        $latestAuditedAt = $latestAnswer?->updated_at ? \Carbon\Carbon::parse($latestAnswer->updated_at)->toDateTimeString() : now()->toDateTimeString();

        \App\Support\RealtimeBroadcaster::emit('audit', 'updated', \App\Support\RealtimeBroadcaster::extractLocations($stockOut), ['stock_out_id' => $stockOut->id]);

        return response()->json([
            'message' => 'Checklist berhasil disimpan',
            'score' => $score,
            'answered' => $totalQuestions,
            'yes_count' => $yesCount,
            'total' => $totalQuestions,
            'audited_at' => $latestAuditedAt,
            'auditor_name' => $latestAuditorName,
            'audited_by' => $latestAuditorName,
        ]);
    }

    /**
     * Get sales data with profit information for audit.
     */
    public function profit(Request $request)
    {
        ini_set('memory_limit', '512M');
        set_time_limit(180);

        try {
            $user = $request->user();
            $userRoleNames = $user->roles->pluck('name')->map('strtolower')->toArray();
            $isGlobalRole = !empty(array_intersect($userRoleNames, ['super_admin', 'owner', 'analist', 'analis', 'developer', 'director', 'general_manager', 'regional_manager']));
            $isRestrictedRole = !empty(array_intersect($userRoleNames, ['leader', 'audit'])) && !$isGlobalRole;

            $branchIds = $user->getAccessibleBranchIds();
            $onlineShopIds = $user->getAccessibleOnlineShopIds();
            $warehouseIds = $user->getAccessibleWarehouseIds();
            $distributorIds = $user->getAccessibleDistributorIds();

            if ($isRestrictedRole && empty($branchIds) && empty($onlineShopIds)) {
                return response()->json([
                    'audit_stats' => [
                        'sudah_diaudit' => 0,
                        'belum_diaudit' => 0,
                        'total_cancel' => 0,
                        'total_transaksi' => 0
                    ],
                    'daily_recap' => [],
                    'summary_totals' => [
                        'total_penjualan' => 0,
                        'total_modal_system' => 0,
                        'total_modal_audit' => 0,
                        'total_profit_system' => 0,
                        'total_profit_audit' => 0,
                        'total_transaksi' => 0,
                        'sudah_diaudit' => 0,
                        'belum_diaudit' => 0
                    ],
                    'user_access' => [
                        'is_global' => false,
                        'branch_ids' => [],
                        'online_shop_ids' => [],
                    ],
                    'daily_sales' => [
                        'data' => [],
                        'current_page' => 1,
                        'last_page' => 1,
                        'total' => 0,
                        'per_page' => 50
                    ]
                ]);
            }

            $logicalNow = now()->hour < 5 ? now()->subDay() : now();
            if ($request->query('period') === 'all' || $request->query('start_date') === 'all' || ($request->has('start_date') && empty($request->start_date) && $request->has('end_date') && empty($request->end_date))) {
                $startDate = '2000-01-01';
                $endDate = now()->toDateString();
            } else {
                $startDate = $request->start_date ?? $logicalNow->copy()->startOfMonth()->toDateString();
                $endDate = $request->end_date ?? $logicalNow->copy()->endOfMonth()->toDateString();
            }

            // Role-based Date Restriction: Only apply if user is NOT in an authorized analytical/audit role
            $canViewHistorical = !empty(array_intersect($userRoleNames, ['audit', 'super_admin', 'admin_produk', 'leader', 'owner', 'analist', 'analis', 'developer']));
            if (!$canViewHistorical) {
                $today = $logicalNow->toDateString();
                $yesterday = $logicalNow->copy()->subDay()->toDateString();
                $startOfThisMonth = $logicalNow->copy()->startOfMonth()->toDateString();
                $startOfLastMonth = $logicalNow->copy()->subMonth()->startOfMonth()->toDateString();

                if ($startDate === $endDate) {
                    if ($startDate < $yesterday) {
                        $startDate = $today;
                        $endDate = $today;
                    }
                } else {
                    if ($startDate < $startOfLastMonth) {
                        $startDate = $startOfThisMonth;
                        if ($endDate < $startOfThisMonth) {
                            $endDate = $logicalNow->copy()->endOfMonth()->toDateString();
                        }
                    }
                    if (date('Y', strtotime($startDate)) < $logicalNow->format('Y')) {
                        $startDate = $startOfThisMonth;
                    }
                }
            }

            $requestedBranchId = $request->branch_id;
            $requestedOnlineShopId = $request->online_shop_id;
            $requestedWarehouseId = $request->warehouse_id;
            $requestedDistributorId = $request->distributor_id;

            // Fallback: If ID is not numeric, it might be a name
            if ($requestedBranchId && !is_numeric($requestedBranchId) && $requestedBranchId !== 'all') {
                $foundBranch = Branch::where('name', 'ilike', '%' . $requestedBranchId . '%')->first();
                $requestedBranchId = $foundBranch ? $foundBranch->id : null;
            }
            if ($requestedOnlineShopId && !is_numeric($requestedOnlineShopId) && $requestedOnlineShopId !== 'all') {
                $foundOs = OnlineShop::where('name', 'ilike', '%' . $requestedOnlineShopId . '%')->first();
                $requestedOnlineShopId = $foundOs ? $foundOs->id : null;
            }
            if ($requestedWarehouseId && !is_numeric($requestedWarehouseId) && $requestedWarehouseId !== 'all') {
                $foundWarehouse = Warehouse::where('name', 'ilike', '%' . $requestedWarehouseId . '%')->first();
                $requestedWarehouseId = $foundWarehouse ? $foundWarehouse->id : null;
            }
            if ($requestedDistributorId && !is_numeric($requestedDistributorId) && $requestedDistributorId !== 'all') {
                $foundDistributor = Distributor::where('name', 'ilike', '%' . $requestedDistributorId . '%')->first();
                $requestedDistributorId = $foundDistributor ? $foundDistributor->id : null;
            }

            // Enforce restriction for Leader & Audit: strictly allow only their assigned branches/shops
            if ($isRestrictedRole) {
                if ($requestedBranchId && $requestedBranchId !== 'all') {
                    if (!in_array((int)$requestedBranchId, array_map('intval', $branchIds))) {
                        $requestedBranchId = !empty($branchIds) ? $branchIds[0] : null;
                    }
                }
                if ($requestedOnlineShopId && $requestedOnlineShopId !== 'all') {
                    if (!in_array((int)$requestedOnlineShopId, array_map('intval', $onlineShopIds))) {
                        $requestedOnlineShopId = !empty($onlineShopIds) ? $onlineShopIds[0] : null;
                    }
                }
            }

            $salesCategories = [
                'shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko',
                'bundling', 'tukar_tambah', 
                'pelunasan_dp', 'dp',
                'pos', 'sale', 'SALE', 'POS', 'Sale', 'Pos', 'PENJUALAN_STORE', 'Penjualan_Store'
            ];

            // Common scope query applicator
            $applyAccessScope = function ($query) use (
                $branchIds, $onlineShopIds, $warehouseIds, $distributorIds,
                $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId,
                $isGlobalRole, $isRestrictedRole
            ) {
                if ($requestedBranchId && $requestedBranchId !== 'all') {
                    $query->where(function ($sq) use ($requestedBranchId) {
                        $sq->where('stock_outs.branch_id', $requestedBranchId)
                            ->orWhere(function ($fallbackQ) use ($requestedBranchId) {
                                $fallbackQ->whereNull('stock_outs.branch_id')
                                    ->whereExists(function ($uq) use ($requestedBranchId) {
                                        $uq->select(DB::raw(1))->from('users')
                                            ->whereRaw('(users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id)')
                                            ->where('users.branch_id', $requestedBranchId);
                                    });
                            });
                    });
                } elseif ($requestedOnlineShopId && $requestedOnlineShopId !== 'all') {
                    $query->where(function ($sq) use ($requestedOnlineShopId) {
                        $sq->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                            ->orWhere(function ($fallbackQ) use ($requestedOnlineShopId) {
                                $fallbackQ->whereNull('stock_outs.online_shop_id')
                                    ->whereExists(function ($uq) use ($requestedOnlineShopId) {
                                        $uq->select(DB::raw(1))->from('users')
                                            ->whereRaw('(users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id)')
                                            ->where('users.online_shop_id', $requestedOnlineShopId);
                                    });
                            });
                    });
                } elseif ($requestedWarehouseId && $requestedWarehouseId !== 'all') {
                    $query->where(function ($sq) use ($requestedWarehouseId) {
                        $sq->where('stock_outs.warehouse_id', $requestedWarehouseId)
                            ->orWhere(function ($fallbackQ) use ($requestedWarehouseId) {
                                $fallbackQ->whereNull('stock_outs.warehouse_id')
                                    ->whereExists(function ($uq) use ($requestedWarehouseId) {
                                        $uq->select(DB::raw(1))->from('users')
                                            ->whereRaw('(users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id)')
                                            ->where('users.warehouse_id', $requestedWarehouseId);
                                    });
                            });
                    });
                } elseif ($requestedDistributorId && $requestedDistributorId !== 'all') {
                    $query->where(function ($sub) use ($requestedDistributorId) {
                        $sub->whereHas('user', fn($uq) => $uq->where('distributor_id', $requestedDistributorId))
                            ->orWhereHas('items', fn($iq) => $iq->where('product_details.distributor_id', $requestedDistributorId))
                            ->orWhereHas('nonHpItems', fn($nq) => $nq->where('stock_out_non_hp_items.distributor_id', $requestedDistributorId));
                    });
                } elseif ($isRestrictedRole) {
                    $query->where(function ($sub) use ($branchIds, $onlineShopIds) {
                        $hasAny = false;
                        if (!empty($branchIds)) {
                            $hasAny = true;
                            $sub->orWhereIn('stock_outs.branch_id', $branchIds)
                                ->orWhere(function ($fallbackQ) use ($branchIds) {
                                    $fallbackQ->whereNull('stock_outs.branch_id')
                                        ->whereExists(function ($uq) use ($branchIds) {
                                            $uq->select(DB::raw(1))->from('users')
                                                ->whereRaw('(users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id)')
                                                ->whereIn('users.branch_id', $branchIds);
                                        });
                                });
                        }
                        if (!empty($onlineShopIds)) {
                            $hasAny = true;
                            $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds)
                                ->orWhere(function ($fallbackQ) use ($onlineShopIds) {
                                    $fallbackQ->whereNull('stock_outs.online_shop_id')
                                        ->whereExists(function ($uq) use ($onlineShopIds) {
                                            $uq->select(DB::raw(1))->from('users')
                                                ->whereRaw('(users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id)')
                                                ->whereIn('users.online_shop_id', $onlineShopIds);
                                        });
                                });
                        }
                        if (!$hasAny) {
                            $sub->whereRaw('1=0');
                        }
                    });
                }
            };

            $branches = Branch::all()->keyBy('id');
            $onlineShops = OnlineShop::all()->keyBy('id');
            $questions = Question::where('category', 'profit')->get();
            $paymentMethods = PaymentMethod::all()->keyBy('id');

            // Pre-fetch Data Harga (ProductPrice) for O(1) matching
            $allProductPrices = ProductPrice::with(['productType.brand'])->get();
            $priceLookupFull = [];
            $priceLookupNameStorage = [];
            $priceLookupNameCondition = [];
            $priceLookupNameOnly = [];

            $normalizeStr = function ($str) {
                if (!$str) return '';
                $s = strtolower(trim($str));
                return preg_replace('/[^a-z0-9]/', '', $s);
            };

            $normStorage = function ($str) {
                if (!$str) return '';
                $s = strtolower(trim($str));
                $s = preg_replace('/\s+/', '', $s);
                if (is_numeric($s)) $s .= 'gb';
                return $s;
            };

            foreach ($allProductPrices as $pp) {
                $cost = (float) $pp->cost_price;
                if ($cost <= 0) continue;

                $brandNorm = $normalizeStr($pp->productType?->brand?->name ?? '');
                $typeNorm = $normalizeStr($pp->productType?->name ?? '');
                $storageNorm = $normStorage($pp->storage ?? $pp->productType?->storage ?? '');
                $condNorm = strtolower($pp->condition ?? 'second');
                if ($condNorm === 'ex_ibox') $condNorm = 'second';

                if ($typeNorm) {
                    if ($brandNorm && $storageNorm) {
                        $priceLookupFull[$brandNorm . '|' . $typeNorm . '|' . $storageNorm . '|' . $condNorm] = $cost;
                    }
                    if ($storageNorm) {
                        $priceLookupNameStorage[$typeNorm . '|' . $storageNorm . '|' . $condNorm] = $cost;
                        $priceLookupNameStorage[$typeNorm . '|' . $storageNorm] = $cost;
                    }
                    $priceLookupNameCondition[$typeNorm . '|' . $condNorm] = $cost;
                    if (!isset($priceLookupNameOnly[$typeNorm])) {
                        $priceLookupNameOnly[$typeNorm] = $cost;
                    }
                }
            }

            $findAdminCost = function ($brand, $name, $storage, $condition) use (
                $priceLookupFull, $priceLookupNameStorage, $priceLookupNameCondition, $priceLookupNameOnly,
                $normalizeStr, $normStorage
            ) {
                $brandNorm = $normalizeStr($brand);
                $typeNorm = $normalizeStr($name);
                $storageNorm = $normStorage($storage);
                $condNorm = strtolower($condition ?: 'second');
                if ($condNorm === 'ex_ibox') $condNorm = 'second';

                // Try parsing storage from name if empty
                if (!$storageNorm && preg_match('/(\d+)\s*(gb|tb)/i', $name, $matches)) {
                    $storageNorm = strtolower($matches[1] . $matches[2]);
                    $cleanName = preg_replace('/(\d+)\s*(gb|tb)/i', '', $name);
                    $cleanTypeNorm = $normalizeStr($cleanName);
                    if ($cleanTypeNorm) {
                        $k = $cleanTypeNorm . '|' . $storageNorm . '|' . $condNorm;
                        if (isset($priceLookupNameStorage[$k])) return $priceLookupNameStorage[$k];
                        $k2 = $cleanTypeNorm . '|' . $storageNorm;
                        if (isset($priceLookupNameStorage[$k2])) return $priceLookupNameStorage[$k2];
                    }
                }

                if ($brandNorm && $typeNorm && $storageNorm) {
                    $k = $brandNorm . '|' . $typeNorm . '|' . $storageNorm . '|' . $condNorm;
                    if (isset($priceLookupFull[$k])) return $priceLookupFull[$k];
                }

                if ($typeNorm && $storageNorm) {
                    $k = $typeNorm . '|' . $storageNorm . '|' . $condNorm;
                    if (isset($priceLookupNameStorage[$k])) return $priceLookupNameStorage[$k];
                    $k2 = $typeNorm . '|' . $storageNorm;
                    if (isset($priceLookupNameStorage[$k2])) return $priceLookupNameStorage[$k2];
                }

                if ($typeNorm) {
                    $k = $typeNorm . '|' . $condNorm;
                    if (isset($priceLookupNameCondition[$k])) return $priceLookupNameCondition[$k];
                    if (isset($priceLookupNameOnly[$typeNorm])) return $priceLookupNameOnly[$typeNorm];
                }

                return 0;
            };

            // Query transactions for the date range
            $dailySalesQuery = StockOut::with([
                'items.product.brandRelation', 
                'items.distributor', 
                'nonHpItems.product.brandRelation', 
                'nonHpItems.distributor', 
                'user.branch', 
                'user.onlineShop', 
                'inventoryUser.branch', 
                'inventoryUser.onlineShop', 
                'branch', 
                'onlineShop', 
                'auditAnswers', 
                'auditProfit.auditor', 
                'paymentMethod',
                'parentDp'
            ])
                ->whereIn('category', $salesCategories)
                ->whereNotIn('category', ['downgrade', 'cancel_penjualan'])
                ->where(function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('reporting_date', [$startDate, $endDate])
                        ->orWhere(function ($sq) use ($startDate, $endDate) {
                            $sq->whereNull('reporting_date')
                                ->whereBetween('created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
                        });
                })
                ->when($request->category && $request->category !== 'all', function ($q) use ($request) {
                    if (in_array($request->category, ['downgrade', 'cancel_penjualan'])) {
                        $q->whereRaw('1=0');
                    } elseif ($request->category === 'orderan_online') {
                        $q->whereIn('category', ['shopee', 'orderan_online']);
                    } else {
                        $q->where('category', $request->category);
                    }
                })
                ->when($request->search, function ($q) use ($request) {
                    $term = trim($request->search);
                    $q->where(function ($sub) use ($term) {
                        $sub->where('receipt_id', 'ilike', "%{$term}%")
                            ->orWhere('customer_name', 'ilike', "%{$term}%")
                            ->orWhere('receiver_name', 'ilike', "%{$term}%")
                            ->orWhere('customer_phone', 'ilike', "%{$term}%")
                            ->orWhere('notes', 'ilike', "%{$term}%")
                            ->orWhereHas('items', function ($iq) use ($term) {
                                $iq->where('imei', 'ilike', "%{$term}%")
                                    ->orWhereHas('product', fn($pq) => $pq->where('name', 'ilike', "%{$term}%"));
                            })
                            ->orWhereHas('nonHpItems', function ($nq) use ($term) {
                                $nq->whereHas('product', fn($pq) => $pq->where('name', 'ilike', "%{$term}%"));
                            });
                    });
                })
                ->when($request->tab && $request->tab !== 'all', function ($q) use ($request) {
                    if ($request->tab === 'hp') {
                        $q->whereHas('items');
                    } elseif ($request->tab === 'non_hp') {
                        $q->whereHas('nonHpItems');
                    }
                })
                ->when($request->source && $request->source !== 'all', function ($q) use ($request) {
                    $sources = is_array($request->source) ? $request->source : explode(',', $request->source);
                    $sources = array_filter(array_map('trim', $sources));

                    if (!empty($sources)) {
                        $q->where(function ($subQ) use ($sources) {
                            foreach ($sources as $idx => $src) {
                                $condition = function ($query) use ($src) {
                                    if ($src === 'angkat_barang') {
                                        $query->whereHas('items', fn($iq) => $iq->where(function ($sub) {
                                            $sub->whereNotNull('trade_in_id')
                                                ->orWhere('supplier_name', 'ilike', '%trade-in%')
                                                ->orWhere('supplier_name', 'ilike', '%trade in%')
                                                ->orWhere('supplier_name', 'ilike', '%angkat barang%')
                                                ->orWhere('notes', 'ilike', '%masuk dari angkat barang%')
                                                ->orWhere('notes', 'ilike', '%trade-in in%')
                                                ->orWhere('notes', 'ilike', '%angkat barang in%');
                                        }));
                                    } elseif ($src === 'refund') {
                                        $query->whereHas('items', fn($iq) => $iq->where(function ($sub) {
                                            $sub->whereNotNull('refund_id')
                                                ->orWhere('supplier_name', 'ilike', '%refund%')
                                                ->orWhere('notes', 'ilike', '%masuk dari refund%')
                                                ->orWhere('notes', 'ilike', '%refund in%');
                                        }));
                                    } elseif ($src === 'tukar_tambah') {
                                        $query->whereHas('items', fn($iq) => $iq->where(function ($sub) {
                                            $sub->whereNotNull('tukar_tambah_id')
                                                ->orWhere('supplier_name', 'ilike', '%tukar tambah%')
                                                ->orWhere('supplier_name', 'ilike', '%tukar_tambah%')
                                                ->orWhere('notes', 'ilike', '%masuk dari tukar tambah%')
                                                ->orWhere('notes', 'ilike', '%tukar tambah in%')
                                                ->orWhere('notes', 'ilike', '%tukar_tambah in%');
                                        }));
                                    } elseif ($src === 'downgrade') {
                                        $query->whereHas('items', fn($iq) => $iq->where(function ($sub) {
                                            $sub->whereNotNull('downgrade_id')
                                                ->orWhere('supplier_name', 'ilike', '%downgrade%')
                                                ->orWhere('notes', 'ilike', '%masuk dari downgrade%')
                                                ->orWhere('notes', 'ilike', '%downgrade in%');
                                        }));
                                    } elseif ($src === 'tukar_unit') {
                                        $query->whereHas('items', fn($iq) => $iq->where(function ($sub) {
                                            $sub->whereNotNull('unit_exchange_id')
                                                ->orWhere('supplier_name', 'ilike', '%exchange%')
                                                ->orWhere('supplier_name', 'ilike', '%tukar unit%')
                                                ->orWhere('supplier_name', 'ilike', '%tukar_unit%')
                                                ->orWhere('notes', 'ilike', '%masuk dari tukar unit%')
                                                ->orWhere('notes', 'ilike', '%tukar unit in%')
                                                ->orWhere('notes', 'ilike', '%exchange in%');
                                        }));
                                    } elseif ($src === 'store') {
                                        $query->where(function ($storeSub) {
                                            $storeSub->whereHas('items', function ($iq) {
                                                $iq->whereNull('trade_in_id')
                                                    ->whereNull('refund_id')
                                                    ->whereNull('tukar_tambah_id')
                                                    ->whereNull('downgrade_id')
                                                    ->whereNull('unit_exchange_id')
                                                    ->where(function ($nq) {
                                                        $nq->whereNull('supplier_name')
                                                            ->orWhere(function ($sq) {
                                                                $sq->where('supplier_name', 'not ilike', '%trade-in%')
                                                                    ->where('supplier_name', 'not ilike', '%trade in%')
                                                                    ->where('supplier_name', 'not ilike', '%angkat barang%')
                                                                    ->where('supplier_name', 'not ilike', '%refund%')
                                                                    ->where('supplier_name', 'not ilike', '%tukar tambah%')
                                                                    ->where('supplier_name', 'not ilike', '%tukar_tambah%')
                                                                    ->where('supplier_name', 'not ilike', '%downgrade%')
                                                                    ->where('supplier_name', 'not ilike', '%exchange%')
                                                                    ->where('supplier_name', 'not ilike', '%tukar unit%')
                                                                    ->where('supplier_name', 'not ilike', '%tukar_unit%');
                                                            });
                                                    })
                                                    ->where(function ($nq) {
                                                        $nq->whereNull('notes')
                                                            ->orWhere(function ($sq) {
                                                                $sq->where('notes', 'not ilike', '%masuk dari tukar tambah%')
                                                                    ->where('notes', 'not ilike', '%tukar tambah in%')
                                                                    ->where('notes', 'not ilike', '%tukar_tambah in%')
                                                                    ->where('notes', 'not ilike', '%masuk dari downgrade%')
                                                                    ->where('notes', 'not ilike', '%downgrade in%')
                                                                    ->where('notes', 'not ilike', '%masuk dari tukar unit%')
                                                                    ->where('notes', 'not ilike', '%tukar unit in%')
                                                                    ->where('notes', 'not ilike', '%exchange in%')
                                                                    ->where('notes', 'not ilike', '%masuk dari refund%')
                                                                    ->where('notes', 'not ilike', '%refund in%')
                                                                    ->where('notes', 'not ilike', '%masuk dari angkat barang%')
                                                                    ->where('notes', 'not ilike', '%trade-in in%')
                                                                    ->where('notes', 'not ilike', '%angkat barang in%');
                                                            });
                                                    });
                                            })
                                            ->orWhereHas('nonHpItems')
                                            ->orWhere('category', 'dp');
                                        });
                                    }
                                };

                                if ($idx === 0) {
                                    $subQ->where($condition);
                                } else {
                                    $subQ->orWhere($condition);
                                }
                            }
                        });
                    }
                })
                ->when($request->distributor_id && $request->distributor_id !== 'all', function ($q) use ($request) {
                    $distId = $request->distributor_id;
                    $q->where(function($sub) use ($distId) {
                        $sub->whereHas('user', fn($uq) => $uq->where('distributor_id', $distId))
                            ->orWhereHas('items', fn($iq) => $iq->where('product_details.distributor_id', $distId))
                            ->orWhereHas('nonHpItems', fn($nq) => $nq->where('stock_out_non_hp_items.distributor_id', $distId));
                    });
                });

            $applyAccessScope($dailySalesQuery);

            $allTransactions = $dailySalesQuery->latest()->get();

            $dailyRecap = [];
            $summaryTotals = [
                'total_penjualan' => 0,
                'total_modal_system' => 0,
                'total_modal_audit' => 0,
                'total_profit_system' => 0,
                'total_profit_audit' => 0,
                'total_transaksi' => 0,
                'sudah_diaudit' => 0,
                'belum_diaudit' => 0,
            ];
            $totalCancelGlobal = 0;
            $processedSales = collect();

            foreach ($allTransactions as $trx) {
                if ($trx->category === 'cancel_penjualan' || $trx->category === 'downgrade') {
                    continue;
                }

                // Resolve Previous DP info for pelunasan_dp
                $prevDpAmount = null;
                $parentDpReceiptId = null;
                if ($trx->category === 'pelunasan_dp') {
                    static $parentDpCache = [];
                    if ($trx->parentDp) {
                        $prevDpAmount = (float) ($trx->parentDp->dp_amount ?: $trx->parentDp->paid_amount ?: $trx->parentDp->selling_price ?: 0);
                        $parentDpReceiptId = $trx->parentDp->receipt_id;
                    } elseif ($trx->parent_dp_id) {
                        if (!array_key_exists($trx->parent_dp_id, $parentDpCache)) {
                            $parentDpCache[$trx->parent_dp_id] = StockOut::find($trx->parent_dp_id);
                        }
                        $parent = $parentDpCache[$trx->parent_dp_id];
                        if ($parent) {
                            $prevDpAmount = (float) ($parent->dp_amount ?: $parent->paid_amount ?: $parent->selling_price ?: 0);
                            $parentDpReceiptId = $parent->receipt_id;
                        }
                    }
                    if (!$prevDpAmount && (float)($trx->dp_amount ?? 0) > 0) {
                        $prevDpAmount = (float) $trx->dp_amount;
                    }
                    if (!$prevDpAmount && !empty($trx->notes)) {
                        if (preg_match('/(?:dp|down\s*payment)[\s:]*(?:rp\.?\s*)?([0-9.,]+)/i', $trx->notes, $matches)) {
                            $cleaned = str_replace(['.', ','], '', $matches[1]);
                            if (is_numeric($cleaned)) {
                                $prevDpAmount = (float) $cleaned;
                            }
                        }
                    }
                }

                $details = [];
                $calculatedTotal = 0;

                // Pre-calculate exact discrepancy to match Omset exactly
                $catLower = strtolower($trx->category);
                $isNormalSales = in_array($catLower, ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'pos', 'sale', 'bundling', 'dp', 'pelunasan_dp']);

                $dbSellingPrice = in_array($catLower, ['dp', 'pelunasan_dp']) ? (float) ($trx->paid_amount ?? 0) : (float) ($trx->selling_price ?? 0);
                $spTotal = 0;
                if ($trx->split_payments) {
                    $sData = is_string($trx->split_payments) ? json_decode($trx->split_payments, true) : $trx->split_payments;
                    if (is_array($sData)) {
                        foreach ($sData as $sp) {
                            $spTotal += abs((float) ($sp['amount'] ?? 0));
                        }
                    }
                }
                $targetTrxOmset = ($spTotal > 0) ? $spTotal : $dbSellingPrice;

                // First, collect Non-HP items. Accessories keep their exact retail price intact.
                $nonHpItemsData = [];
                $nonHpTotal = 0;

                $jsonItems = $trx->non_hp_items;
                if (is_array($jsonItems) && count($jsonItems) > 0) {
                    $productMap = $trx->nonHpItems->pluck('product', 'product_id');
                    foreach ($jsonItems as $idx => $itemData) {
                        $product = $productMap[$itemData['product_id'] ?? null] ?? null;
                        $basePrice = (float) ($itemData['selling_price'] ?? ($itemData['price'] ?? ($product?->price ?? 0)));
                        $qty = (int) ($itemData['quantity'] ?? 1);
                        $nonHpTotal += ($basePrice * $qty);

                        $rawNotes = (string) ($itemData['bundle_name'] ?? ($itemData['notes'] ?? ''));
                        $isBundle = str_contains(strtolower($rawNotes), 'paket') || str_contains(strtolower($rawNotes), 'bundle');
                        $bundleName = $isBundle ? trim(str_replace(['📦', 'paket bundling:', 'Paket Bundling:', 'paket promo:', 'Paket Promo:'], '', $rawNotes)) : null;

                        $nonHpItemsData[] = [
                            'id' => 'nonhp_json_' . $idx,
                            'name' => $product ? $product->name : ($itemData['product_name'] ?? 'Item Non-HP'),
                            'qty' => $qty,
                            'base_price' => $basePrice,
                            'is_fixed' => true,
                            'brand' => $product?->brand ?? $product?->brandRelation?->name ?? '-',
                            'type' => 'Non-HP',
                            'distributor' => '-',
                            'distributor_id' => null,
                            'raw_cost_price' => (float) ($product?->cost_price ?? 0),
                            'source_type' => 'store',
                            'source_label' => 'In Store',
                            'default_preset_label' => 'Default (input awal)',
                            'bundle_name' => $bundleName ? ('Paket Promo: ' . ltrim($bundleName, ': ')) : null,
                        ];
                    }
                } else {
                    foreach ($trx->nonHpItems as $nhp) {
                        $basePrice = (float) (($nhp->selling_price > 0) ? $nhp->selling_price : ($nhp->product?->price ?? 0));
                        $qty = (int) ($nhp->quantity ?? 1);
                        $nonHpTotal += ($basePrice * $qty);

                        $rawNotes = (string) ($nhp->notes ?? '');
                        $isBundle = str_contains(strtolower($rawNotes), 'paket') || str_contains(strtolower($rawNotes), 'bundle');
                        $bundleName = $isBundle ? trim(str_replace(['📦', 'paket bundling:', 'Paket Bundling:', 'paket promo:', 'Paket Promo:'], '', $rawNotes)) : null;

                        $nonHpItemsData[] = [
                            'id' => 'nonhp_' . $nhp->id,
                            'name' => $nhp->product?->name ?? 'Unknown Item',
                            'qty' => $qty,
                            'base_price' => $basePrice,
                            'is_fixed' => true,
                            'brand' => $nhp->product?->brand ?? $nhp->product?->brandRelation?->name ?? '-',
                            'type' => 'Non-HP',
                            'distributor' => $nhp->distributor?->name ?? '-',
                            'distributor_id' => $nhp->distributor_id ?? null,
                            'raw_cost_price' => (float) ($nhp->product?->cost_price ?? 0),
                            'source_type' => 'store',
                            'source_label' => 'In Store',
                            'default_preset_label' => 'Default (input awal)',
                            'bundle_name' => $bundleName ? ('Paket Promo: ' . ltrim($bundleName, ': ')) : null,
                        ];
                    }
                }

                // Second, collect HP items
                $hpItemsData = [];
                $hpBaseTotal = 0;
                foreach ($trx->items as $item) {
                    $basePrice = (float) (($item->pivot->selling_price > 0) ? $item->pivot->selling_price : (($item->selling_price > 0) ? $item->selling_price : ($item->product?->price ?? 0)));
                    $hpBaseTotal += $basePrice;

                    $rawNotes = (string) ($item->notes ?? '');
                    $pivotNotes = (string) ($item->pivot->notes ?? '');
                    $cleanNotes = preg_replace('/keluar\s+melalui[^\r\n]*/i', '', $rawNotes);
                    $cleanNotes = preg_replace('/batal\s+(transaksi|angkat\s+barang)[^\r\n]*/i', '', $cleanNotes);
                    $inNotesLower = strtolower(trim($cleanNotes));
                    $suppLower = strtolower(trim((string) ($item->supplier_name ?? '')));

                    $sourceType = 'store';
                    $sourceLabel = 'In Store';
                    $defaultPresetLabel = 'Default (input awal)';

                    if ($item->trade_in_id 
                        || str_contains($suppLower, 'trade-in') || str_contains($suppLower, 'trade in') || str_contains($suppLower, 'angkat barang')
                        || str_contains($inNotesLower, 'masuk dari angkat barang') || str_contains($inNotesLower, 'trade-in in') || str_contains($inNotesLower, 'trade in in') || str_contains($inNotesLower, 'angkat barang in')
                        || (str_contains($inNotesLower, 'angkat barang') && !str_contains($inNotesLower, 'keluar'))) {
                        $sourceType = 'angkat_barang';
                        $sourceLabel = 'In Angkat Barang';
                        $defaultPresetLabel = 'Default (in angkat barang)';
                    } elseif ($item->refund_id 
                        || str_contains($suppLower, 'refund') 
                        || str_contains($inNotesLower, 'masuk dari refund') || str_contains($inNotesLower, 'refund in')
                        || (str_contains($inNotesLower, 'refund') && !str_contains($inNotesLower, 'keluar'))) {
                        $sourceType = 'refund';
                        $sourceLabel = 'In Refund';
                        $defaultPresetLabel = 'Default (in refund)';
                    } elseif ($item->tukar_tambah_id 
                        || str_contains($suppLower, 'tukar tambah') || str_contains($suppLower, 'tukar_tambah')
                        || str_contains($inNotesLower, 'masuk dari tukar tambah') || str_contains($inNotesLower, 'tukar tambah in') || str_contains($inNotesLower, 'tukar_tambah in')
                        || (str_contains($inNotesLower, 'tukar tambah') && !str_contains($inNotesLower, 'keluar'))) {
                        $sourceType = 'tukar_tambah';
                        $sourceLabel = 'In Tukar Tambah';
                        $defaultPresetLabel = 'Default (in tukar tambah)';
                    } elseif ($item->downgrade_id 
                        || str_contains($suppLower, 'downgrade')
                        || str_contains($inNotesLower, 'masuk dari downgrade') || str_contains($inNotesLower, 'downgrade in')
                        || (str_contains($inNotesLower, 'downgrade') && !str_contains($inNotesLower, 'keluar'))) {
                        $sourceType = 'downgrade';
                        $sourceLabel = 'In Downgrade';
                        $defaultPresetLabel = 'Default (in downgrade)';
                    } elseif ($item->unit_exchange_id 
                        || str_contains($suppLower, 'tukar unit') || str_contains($suppLower, 'tukar_unit') || str_contains($suppLower, 'exchange')
                        || str_contains($inNotesLower, 'masuk dari tukar unit') || str_contains($inNotesLower, 'tukar unit in') || str_contains($inNotesLower, 'exchange in')
                        || (str_contains($inNotesLower, 'tukar unit') && !str_contains($inNotesLower, 'keluar'))) {
                        $sourceType = 'tukar_unit';
                        $sourceLabel = 'In Tukar Unit';
                        $defaultPresetLabel = 'Default (in tukar unit)';
                    }

                    $bundleNotes = $pivotNotes ?: $rawNotes;
                    $isBundle = str_contains(strtolower($bundleNotes), 'paket') || str_contains(strtolower($bundleNotes), 'bundle');
                    $bundleName = $isBundle ? trim(str_replace(['📦', 'paket bundling:', 'Paket Bundling:', 'paket promo:', 'Paket Promo:'], '', $bundleNotes)) : null;

                    $hpItemsData[] = [
                        'id' => 'hp_' . $item->id,
                        'name' => $item->product?->name ?? 'Unknown HP',
                        'qty' => 1,
                        'base_price' => $basePrice,
                        'is_fixed' => true,
                        'brand' => $item->product?->brand ?? $item->product?->brandRelation?->name ?? '-',
                        'type' => 'HP',
                        'imei' => $item->imei ?? '-',
                        'storage' => $item->storage ?? null,
                        'color' => $item->color ?? null,
                        'condition' => strtolower(trim((string) ($item->condition ?? 'second'))),
                        'distributor' => $item->distributor?->name ?? ($item->supplier_name ?: '-'),
                        'distributor_id' => $item->distributor_id ?? null,
                        'raw_cost_price' => (float) ($item->cost_price ?? 0),
                        'source_type' => $sourceType,
                        'source_label' => $sourceLabel,
                        'default_preset_label' => $defaultPresetLabel,
                        'bundle_name' => $bundleName ? ('Paket Promo: ' . ltrim($bundleName, ': ')) : null,
                    ];
                }

                $hpCount = count($hpItemsData);

                // Price Allocation:
                // Non-HP items maintain exact base prices (e.g. charger 100k stays 100k, cable stays 100k)
                // Any bundle or transaction difference is cleanly absorbed by HP unit(s)
                if ($hpCount > 0) {
                    $remainingHpOmset = ($isNormalSales && $targetTrxOmset > 0) ? max(0, $targetTrxOmset - $nonHpTotal) : $hpBaseTotal;

                    if ($hpCount === 1) {
                        $hpItemsData[0]['final_price'] = ($isNormalSales && $targetTrxOmset > 0) ? $remainingHpOmset : $hpItemsData[0]['base_price'];
                    } else {
                        $allocatedSoFar = 0;
                        foreach ($hpItemsData as $hIdx => &$hData) {
                            if ($hIdx === $hpCount - 1) {
                                $hData['final_price'] = max(0, $remainingHpOmset - $allocatedSoFar);
                            } else {
                                $ratio = ($hpBaseTotal > 0) ? ($hData['base_price'] / $hpBaseTotal) : (1 / $hpCount);
                                $allocated = round($remainingHpOmset * $ratio);
                                $hData['final_price'] = $allocated;
                                $allocatedSoFar += $allocated;
                            }
                        }
                        unset($hData);
                    }

                    foreach ($nonHpItemsData as &$nhpData) {
                        $nhpData['final_price'] = $nhpData['base_price'];
                    }
                    unset($nhpData);
                } else {
                    // Pure Non-HP transaction: if omset difference exists, distribute cleanly with integer rounding
                    if ($isNormalSales && $nonHpTotal > 0 && $targetTrxOmset > 0 && round($nonHpTotal) != round($targetTrxOmset)) {
                        $allocatedSoFar = 0;
                        $totalNhp = count($nonHpItemsData);
                        foreach ($nonHpItemsData as $nIdx => &$nhpData) {
                            if ($nIdx === $totalNhp - 1) {
                                $rem = max(0, $targetTrxOmset - $allocatedSoFar);
                                $nhpData['final_price'] = round($rem / max(1, $nhpData['qty']));
                            } else {
                                $ratio = ($nhpData['base_price'] * $nhpData['qty']) / $nonHpTotal;
                                $allocated = round($targetTrxOmset * $ratio);
                                $nhpData['final_price'] = round($allocated / max(1, $nhpData['qty']));
                                $allocatedSoFar += ($nhpData['final_price'] * $nhpData['qty']);
                            }
                        }
                        unset($nhpData);
                    } else {
                        foreach ($nonHpItemsData as &$nhpData) {
                            $nhpData['final_price'] = $nhpData['base_price'];
                        }
                        unset($nhpData);
                    }
                }

                // Push HP Items to details
                foreach ($hpItemsData as $hData) {
                    $price = (float) round($hData['final_price']);
                    $details[] = [
                        'id' => $hData['id'],
                        'name' => $hData['name'],
                        'qty' => $hData['qty'],
                        'price' => $price,
                        'is_fixed' => true,
                        'brand' => $hData['brand'],
                        'type' => $hData['type'],
                        'imei' => $hData['imei'],
                        'storage' => $hData['storage'],
                        'color' => $hData['color'] ?? null,
                        'condition' => $hData['condition'],
                        'distributor' => $hData['distributor'],
                        'distributor_id' => $hData['distributor_id'],
                        'raw_cost_price' => $hData['raw_cost_price'],
                        'source_type' => $hData['source_type'],
                        'source_label' => $hData['source_label'],
                        'default_preset_label' => $hData['default_preset_label'],
                        'bundle_name' => $hData['bundle_name'],
                    ];
                    $calculatedTotal += $price;
                }

                // Push Non-HP Items to details
                foreach ($nonHpItemsData as $nhpData) {
                    $price = (float) round($nhpData['final_price']);
                    $details[] = [
                        'id' => $nhpData['id'],
                        'name' => $nhpData['name'],
                        'qty' => $nhpData['qty'],
                        'price' => $price,
                        'is_fixed' => true,
                        'brand' => $nhpData['brand'],
                        'type' => 'Non-HP',
                        'distributor' => $nhpData['distributor'],
                        'distributor_id' => $nhpData['distributor_id'],
                        'raw_cost_price' => $nhpData['raw_cost_price'],
                        'source_type' => 'store',
                        'source_label' => 'In Store',
                        'default_preset_label' => 'Default (input awal)',
                        'bundle_name' => $nhpData['bundle_name'],
                    ];
                    $calculatedTotal += ($price * $nhpData['qty']);
                }

                // Fallback for DP, Refund DP, and transactions where items are not in items/nonHpItems
                if (empty($details) && $catLower === 'dp') {
                    $noteParts = explode("\n", $trx->notes ?? '', 2);
                    $actualNote = isset($noteParts[1]) ? trim($noteParts[1]) : (trim($noteParts[0]) ?: null);

                    $dpDate = $trx->created_at ? $trx->created_at->format('d M Y') : '-';
                    $custName = trim($trx->customer_name ?? $trx->receiver_name ?? '');

                    $productNameStr = trim($noteParts[0] ?? '');
                    if (!$productNameStr || strtolower($productNameStr) === 'dp') {
                        $itemName = "DP : " . ($custName ? $custName . " " : "") . $dpDate;
                    } else {
                        $itemName = str_ireplace('pstore unit', '', $productNameStr);
                    }

                    $dpAmt = (float) ($trx->dp_amount ?? 0);
                    $paidAmt = (float) ($trx->paid_amount ?? 0);
                    $sellAmt = (float) ($trx->selling_price ?? 0);
                    $finalItemPrice = $targetTrxOmset > 0 ? $targetTrxOmset : ($dpAmt > 0 ? $dpAmt : ($paidAmt > 0 ? $paidAmt : $sellAmt));

                    $brand = '-';
                    $lowerName = strtolower($itemName);
                    if (str_contains($lowerName, 'iphone') || str_contains($lowerName, 'apple') || str_contains($lowerName, 'ipad')) {
                        $brand = 'iPhone';
                    } elseif (str_contains($lowerName, 'realme')) {
                        $brand = 'Realme';
                    } elseif (str_contains($lowerName, 'samsung')) {
                        $brand = 'Samsung';
                    } elseif (str_contains($lowerName, 'xiaomi') || str_contains($lowerName, 'redmi') || str_contains($lowerName, 'poco')) {
                        $brand = 'Xiaomi';
                    } elseif (str_contains($lowerName, 'oppo')) {
                        $brand = 'Oppo';
                    } elseif (str_contains($lowerName, 'vivo')) {
                        $brand = 'Vivo';
                    } elseif (str_contains($lowerName, 'infinix')) {
                        $brand = 'Infinix';
                    }

                    $details[] = [
                        'id' => 'dp_' . $trx->id,
                        'name' => $itemName,
                        'qty' => 1,
                        'price' => $finalItemPrice,
                        'is_fixed' => true,
                        'brand' => $brand,
                        'type' => 'DP',
                        'imei' => '-',
                        'storage' => null,
                        'condition' => 'second',
                        'distributor' => '-',
                        'distributor_id' => null,
                        'raw_cost_price' => 0,
                        'source_type' => 'store',
                        'source_label' => 'In Store',
                        'default_preset_label' => 'Default (input awal)',
                    ];
                    $calculatedTotal += $finalItemPrice;
                } elseif (empty($details) && $catLower === 'refund_dp') {
                    $noteParts = explode("\n", $trx->notes ?? '', 2);
                    $productNameStr = trim($noteParts[0] ?? '');
                    $itemName = "Refund DP: " . ($productNameStr ?: ($trx->customer_name ?: ''));

                    $dpAmt = (float) ($trx->dp_amount ?? 0);
                    $paidAmt = (float) ($trx->paid_amount ?? 0);
                    $sellAmt = (float) ($trx->selling_price ?? 0);
                    $finalItemPrice = $targetTrxOmset > 0 ? $targetTrxOmset : ($dpAmt > 0 ? $dpAmt : ($paidAmt > 0 ? $paidAmt : $sellAmt));

                    $details[] = [
                        'id' => 'refund_dp_' . $trx->id,
                        'name' => $itemName,
                        'qty' => 1,
                        'price' => -$finalItemPrice,
                        'is_fixed' => true,
                        'brand' => '-',
                        'type' => 'Refund DP',
                        'imei' => '-',
                        'storage' => null,
                        'condition' => '-',
                        'distributor' => '-',
                        'distributor_id' => null,
                        'raw_cost_price' => 0,
                        'source_type' => 'store',
                        'source_label' => 'In Store',
                        'default_preset_label' => 'Default (input awal)',
                    ];
                    $calculatedTotal += -$finalItemPrice;
                } elseif (empty($details)) {
                    $noteParts = explode("\n", $trx->notes ?? '', 2);
                    $productNameStr = trim($noteParts[0] ?? '');
                    $itemName = $productNameStr ?: ($trx->category ?: 'Item Transaksi');
                    $price = $targetTrxOmset > 0 ? $targetTrxOmset : (float) ($trx->selling_price ?: $trx->paid_amount ?: 0);
                    $details[] = [
                        'id' => 'trx_' . $trx->id,
                        'name' => $itemName,
                        'qty' => 1,
                        'price' => $price,
                        'is_fixed' => true,
                        'brand' => '-',
                        'type' => strtoupper($trx->category ?: 'Item'),
                        'imei' => '-',
                        'storage' => null,
                        'condition' => '-',
                        'distributor' => '-',
                        'distributor_id' => null,
                        'raw_cost_price' => 0,
                        'source_type' => 'store',
                        'source_label' => 'In Store',
                        'default_preset_label' => 'Default (input awal)',
                    ];
                    $calculatedTotal += $price;
                }

                // Outlet Name (Pre-fetched)
                $sourceUser = $trx->inventoryUser ?? $trx->user;
                $outletName = 'APEX POS';
                if ($trx->branch_id && isset($branches[$trx->branch_id])) {
                    $outletName = $branches[$trx->branch_id]->name;
                } elseif ($trx->online_shop_id && isset($onlineShops[$trx->online_shop_id])) {
                    $outletName = $onlineShops[$trx->online_shop_id]->name;
                } elseif ($sourceUser) {
                    if ($sourceUser->branch_id && isset($branches[$sourceUser->branch_id]))
                        $outletName = $branches[$sourceUser->branch_id]->name;
                    elseif ($sourceUser->online_shop_id && isset($onlineShops[$sourceUser->online_shop_id]))
                        $outletName = $onlineShops[$sourceUser->online_shop_id]->name;
                }

                // Profit & Audit Logic
                $savedProfit = $trx->auditProfit;
                $itemsModalData = $savedProfit ? ($savedProfit->items_modal ?? []) : [];
                $totalHargaModal = 0;
                $totalDefaultModal = 0;
                foreach ($details as &$detail) {
                    $itemJualTotal = $detail['price'] * $detail['qty'];

                    // Admin Harga match
                    $isItemNonHp = ($detail['type'] ?? '') === 'Non-HP' || strtolower($detail['brand'] ?? '') === 'non-hp';
                    if ($isItemNonHp) {
                        $adminCost = $findAdminCost('', $detail['name'], '', '');
                    } else {
                        $adminCost = $findAdminCost($detail['brand'] ?? '', $detail['name'] ?? '', $detail['storage'] ?? '', $detail['condition'] ?? 'second');
                    }

                    // Waterfall By System (Otomatis):
                    // 1. Default (dari input manual di stok masuk, tukar tambah masuk, downgrade masuk, refund, angkat barang)
                    // 2. Admin Harga (dari Data Harga / ProductPrice)
                    // 3. Fallback persentase:
                    //    - 10% non hp (modal 90%)
                    //    - 6% ip second n android (modal 94%)
                    //    - 3% ip new (modal 97%)
                    $rawCost = (float)($detail['raw_cost_price'] ?? 0);
                    if ($rawCost > 0) {
                        $defaultItemModal = $rawCost;
                    } elseif ($adminCost > 0) {
                        $defaultItemModal = $adminCost;
                    } else {
                        if ($itemJualTotal > 0) {
                            if ($isItemNonHp) {
                                $defaultItemModal = round($itemJualTotal * 0.90);
                            } else {
                                $brandLower = strtolower($detail['brand'] ?? '');
                                $nameLower = strtolower($detail['name'] ?? '');
                                $isApple = str_contains($brandLower, 'apple') || str_contains($nameLower, 'iphone') || str_contains($nameLower, 'ipad');
                                
                                // Status New dan Second diambil dari kolom condition database (product_details.condition)
                                $cond = strtolower(trim((string) ($detail['condition'] ?? 'second')));
                                $isNew = ($cond === 'new' || str_contains($cond, 'baru'));

                                if ($isApple) {
                                    // iPhone: New = 3% (modal 97%), Second = 6% (modal 94%)
                                    $defaultItemModal = $isNew ? round($itemJualTotal * 0.97) : round($itemJualTotal * 0.94);
                                } else {
                                    // Android: New = 3% (modal 97%), Second = 6% (modal 94%)
                                    $defaultItemModal = $isNew ? round($itemJualTotal * 0.97) : round($itemJualTotal * 0.94);
                                }
                            }
                        } else {
                            $defaultItemModal = 0;
                        }
                    }

                    $savedItemModal = isset($itemsModalData[$detail['id']]) ? (float) $itemsModalData[$detail['id']] : null;
                    $effectiveItemModal = $savedItemModal ?? $defaultItemModal;

                    $detail['admin_harga_modal'] = $adminCost;
                    $detail['harga_jual'] = $itemJualTotal;
                    $detail['default_harga_modal'] = $defaultItemModal;
                    $detail['harga_modal'] = $savedItemModal;
                    $detail['profit'] = $savedItemModal !== null ? ($itemJualTotal - $savedItemModal) : 0;
                    $detail['profit_system'] = $itemJualTotal - $defaultItemModal;
                    $detail['profit_audit'] = $savedItemModal !== null ? ($itemJualTotal - $savedItemModal) : null;
                    $detail['has_saved_modal'] = $savedItemModal !== null;

                    $totalHargaModal += $effectiveItemModal;
                    $totalDefaultModal += $defaultItemModal;
                }
                unset($detail);

                $catLower = strtolower($trx->category);
                $isRefund = in_array($catLower, ['refund', 'refund_dp']);

                $dpVal = (float)($trx->dp_amount ?? 0);
                $paidVal = (float)($trx->paid_amount ?? 0);
                $sellVal = (float)($trx->selling_price ?? 0);
                $effectiveDpVal = ($paidVal > 0 ? $paidVal : ($dpVal > 0 ? $dpVal : $sellVal));
                if ($catLower === 'tukar_tambah' && $calculatedTotal > 0) {
                    $hargaJual = $calculatedTotal;
                } else {
                    $hargaJual = ($spTotal > 0) ? $spTotal : (in_array($catLower, ['dp', 'pelunasan_dp']) ? $effectiveDpVal : $sellVal);
                    if ($hargaJual == 0 && $calculatedTotal != 0) {
                        $hargaJual = $calculatedTotal;
                    }
                }
                $answers = $trx->auditAnswers->filter(fn($a) => $questions->contains('id', $a->question_id) || $a->question_id === null);
                $yesCount = $answers->where('answer', true)->count();
                $totalQuestions = $questions->count();
                foreach ($questions as $cq) {
                    $existingAns = $answers->firstWhere('question_id', $cq->id);
                    if ($existingAns && $existingAns->question_content && $existingAns->question_content !== $cq->content)
                        $totalQuestions++;
                }
                foreach ($answers as $ans)
                    if ($ans->question_id === null || !$questions->contains('id', $ans->question_id))
                        $totalQuestions++;

                $auditScore = ($answers->isNotEmpty() && $totalQuestions > 0) ? round(($yesCount / $totalQuestions) * 100) : null;

                $hasChecklistAudit = ($auditScore !== null) || ($trx->audit_score !== null) || !empty($trx->latest_auditor_name) || !empty($trx->audited_at) || ($answers->isNotEmpty());
                $hasSavedProfit = ($savedProfit !== null);
                $isAudited = $hasSavedProfit || $hasChecklistAudit;

                $hargaModal = $savedProfit ? (float) $savedProfit->harga_modal : null;
                $defaultHargaModal = $totalDefaultModal > 0 ? $totalDefaultModal : ($hargaJual > 0 ? round($hargaJual * 0.94) : 0);
                
                // Ketika belum diaudit, nilai modal audit & profit audit bernilai NOL
                if ($isAudited) {
                    $effectiveModalAudit = $savedProfit ? $hargaModal : $defaultHargaModal;
                    $profitAudit = $hargaJual - $effectiveModalAudit;
                } else {
                    $effectiveModalAudit = 0;
                    $profitAudit = 0;
                }
                $profitSystem = $hargaJual - $defaultHargaModal;
                $profit = $profitAudit;

                // Split Payments (Pre-fetched)
                $processedSplitPayments = [];
                if ($trx->split_payments) {
                    $splits = is_string($trx->split_payments) ? json_decode($trx->split_payments, true) : $trx->split_payments;
                    foreach ((array) $splits as $sp) {
                        $mid = $sp['payment_method_id'] ?? ($sp['method_id'] ?? null);
                        $processedSplitPayments[] = ['method_name' => $paymentMethods[$mid]->name ?? 'Unknown', 'amount' => (float) ($sp['amount'] ?? 0)];
                    }
                }

                $trxDateStr = $trx->reporting_date 
                    ? (is_string($trx->reporting_date) ? substr($trx->reporting_date, 0, 10) : $trx->reporting_date->format('Y-m-d'))
                    : ($trx->created_at ? $trx->created_at->format('Y-m-d') : date('Y-m-d'));
                $trxTimeStr = $trx->created_at ? $trx->created_at->format('H:i:s') : '00:00:00';
                $fullTrxDate = "{$trxDateStr} {$trxTimeStr}";

                $savedNotes = $savedProfit ? ($savedProfit->notes ?? ($savedProfit->items_modal['__notes'] ?? null)) : null;

                $displayNotes = $trx->notes;
                if ($catLower === 'penjualan_online_toko') {
                    $locParts = array_filter([$trx->shopee_city, $trx->shopee_province]);
                    $locStr = !empty($locParts) ? implode(', ', $locParts) : null;
                    if ($locStr) {
                        if (!$displayNotes) {
                            $displayNotes = $locStr;
                        } elseif (!str_contains($displayNotes, $trx->shopee_city ?? '---') && !str_contains($displayNotes, $trx->shopee_province ?? '---')) {
                            $displayNotes = $locStr . ' | ' . $displayNotes;
                        }
                    }
                }

                $trxData = [
                    'id' => $trx->id,
                    'date' => $fullTrxDate,
                    'reporting_date' => $trxDateStr,
                    'created_at' => $trx->created_at?->toDateTimeString(),
                    'updated_at' => $trx->updated_at?->toDateTimeString(),
                    'order_no' => $trx->receipt_id,
                    'receipt_id' => $trx->receipt_id,
                    'customer_name' => $trx->customer_name ?? $trx->receiver_name ?? '-',
                    'customer_phone' => $trx->customer_phone ?: $trx->customer_wa ?: $trx->shopee_phone ?: '-',
                    'customer_wa' => $trx->customer_wa ?: $trx->customer_phone ?: '-',
                    'category' => $trx->category,
                    'qty' => count($details),
                    'items' => $details,
                    'harga_jual' => $hargaJual,
                    'harga_modal' => $savedProfit ? $hargaModal : ($isAudited ? $defaultHargaModal : null),
                    'default_harga_modal' => $defaultHargaModal,
                    'profit' => $profit,
                    'profit_system' => $profitSystem,
                    'profit_audit' => $isAudited ? $profitAudit : null,
                    'total_modal_system' => $defaultHargaModal,
                    'total_modal_audit' => $effectiveModalAudit,
                    'is_audited' => $isAudited,
                    'branch' => ($trx->branch_id ? $branches->get($trx->branch_id) : null)
                        ?? ($trx->inventoryUser?->branch_id ? $branches->get($trx->inventoryUser->branch_id) : null)
                        ?? ($trx->user?->branch_id ? $branches->get($trx->user->branch_id) : null),
                    'online_shop' => ($trx->online_shop_id ? $onlineShops->get($trx->online_shop_id) : null)
                        ?? ($trx->inventoryUser?->online_shop_id ? $onlineShops->get($trx->inventoryUser->online_shop_id) : null)
                        ?? ($trx->user?->online_shop_id ? $onlineShops->get($trx->user->online_shop_id) : null),
                    'branch_name' => $outletName,
                    'outlet_name' => $outletName,
                    'audit_score' => $auditScore ?? $trx->audit_score,
                    'latest_auditor_name' => $trx->latest_auditor_name,
                    'auditor_name' => $savedProfit?->auditor?->name ?? $trx->latest_auditor_name ?? ($answers->first()?->auditor?->name ?? null),
                    'audited_at' => $savedProfit?->updated_at 
                        ? ($savedProfit->updated_at instanceof \DateTimeInterface ? $savedProfit->updated_at->toDateTimeString() : (string)$savedProfit->updated_at)
                        : ($trx->audited_at ? ($trx->audited_at instanceof \DateTimeInterface ? $trx->audited_at->toDateTimeString() : (string)$trx->audited_at) : null),
                    'source_types' => array_values(array_unique(array_filter(array_column($details, 'source_type')))),
                    'audit_total' => $totalQuestions,
                    'audit_yes' => $yesCount,
                    'previous_dp_amount' => $prevDpAmount,
                    'parent_dp_receipt_id' => $parentDpReceiptId,
                    'notes' => $displayNotes,
                    'raw_notes' => $trx->notes,
                    'reason' => $trx->reason ?? $trx->notes,
                    'description' => $trx->description ?? $trx->notes,
                    'audit_notes' => $savedNotes,
                    'sales_name' => $trx->sales_account ?? $trx->inventoryUser?->name ?? $trx->user?->name ?? '-',
                    'sales_account' => $trx->sales_account,
                    'inventory_account_name' => $trx->inventoryUser->full_name ?? $trx->user->full_name ?? '-',
                    'payment_method_name' => $trx->paymentMethod->name ?? ($trx->payment_method_name ?? '-'),
                    'split_payments_data' => $processedSplitPayments,
                    'selling_price' => $hargaJual,
                    'grand_total' => $hargaJual,
                    'total_discount' => (float) ($trx->total_discount ?? 0),
                    'global_discount_value' => (float) ($trx->global_discount_value ?? 0),
                    'original_price' => (float) ($hargaJual + ($trx->total_discount ?? 0)),
                    'proof_image' => $trx->proof_image ? (str_starts_with($trx->proof_image, 'http') ? $trx->proof_image : asset('storage/' . $trx->proof_image)) : null,
                    'proof_images' => $trx->proof_images ?? [],
                    'payment_proof_image' => $trx->payment_proof_image ? (str_starts_with($trx->payment_proof_image, 'http') ? $trx->payment_proof_image : asset('storage/' . $trx->payment_proof_image)) : null,
                    'payment_proof_images' => $trx->payment_proof_images ? collect($trx->payment_proof_images)->map(fn($img) => str_starts_with($img, 'http') ? $img : asset('storage/' . $img))->toArray() : [],
                ];

                if (!isset($dailyRecap[$trxDateStr])) {
                    $dailyRecap[$trxDateStr] = [
                        'dateStr' => $trxDateStr,
                        'count' => 0,
                        'unAuditedCount' => 0,
                        'totalPenjualan' => 0,
                        'totalModalSystem' => 0,
                        'totalModalAudit' => 0,
                        'totalProfitSystem' => 0,
                        'totalProfitAudit' => 0,
                    ];
                }

                if ($isAudited) {
                    $summaryTotals['sudah_diaudit']++;
                    $summaryTotals['total_penjualan'] += $hargaJual;
                    $summaryTotals['total_modal_audit'] += $effectiveModalAudit;
                    $summaryTotals['total_profit_audit'] += $profitAudit;
                    $dailyRecap[$trxDateStr]['totalPenjualan'] += $hargaJual;
                    $dailyRecap[$trxDateStr]['totalModalAudit'] += $effectiveModalAudit;
                    $dailyRecap[$trxDateStr]['totalProfitAudit'] += $profitAudit;
                } else {
                    $dailyRecap[$trxDateStr]['unAuditedCount']++;
                    $summaryTotals['belum_diaudit']++;
                }

                $dailyRecap[$trxDateStr]['count']++;
                $dailyRecap[$trxDateStr]['totalModalSystem'] += $defaultHargaModal;
                $dailyRecap[$trxDateStr]['totalProfitSystem'] += $profitSystem;

                $summaryTotals['total_modal_system'] += $defaultHargaModal;
                $summaryTotals['total_profit_system'] += $profitSystem;
                $summaryTotals['total_transaksi']++;

                $processedSales->push($trxData);
            }

            krsort($dailyRecap);

            // Filter processedSales by audit_status if specified so summaryTotals retain global stats
            if ($request->audit_status && $request->audit_status !== 'all') {
                if ($request->audit_status === 'belum') {
                    $processedSales = $processedSales->filter(fn($item) => empty($item['is_audited']))->values();
                } elseif ($request->audit_status === 'sudah') {
                    $processedSales = $processedSales->filter(fn($item) => !empty($item['is_audited']))->values();
                }
            }

            $perPageParam = $request->query('per_page', '50');
            $page = max(1, (int) $request->query('page', 1));
            $totalCount = $processedSales->count();

            if ($perPageParam === 'all') {
                $paginatedSales = $processedSales->values()->all();
                $lastPage = 1;
                $perPage = $totalCount;
            } else {
                $perPage = min(max((int)$perPageParam, 10), 500);
                $paginatedSales = $processedSales->slice(($page - 1) * $perPage, $perPage)->values()->all();
                $lastPage = max(1, (int) ceil($totalCount / $perPage));
            }

            return response()->json([
                'audit_stats' => [
                    'sudah_diaudit' => $summaryTotals['sudah_diaudit'],
                    'belum_diaudit' => $summaryTotals['belum_diaudit'],
                    'total_cancel' => 0,
                    'total_transaksi' => $summaryTotals['total_transaksi']
                ],
                'daily_recap' => array_values($dailyRecap),
                'summary_totals' => $summaryTotals,
                'user_access' => [
                    'is_global' => $isGlobalRole,
                    'branch_ids' => $branchIds,
                    'online_shop_ids' => $onlineShopIds,
                ],
                'daily_sales' => [
                    'data' => $paginatedSales,
                    'current_page' => $page,
                    'last_page' => $lastPage,
                    'total' => $totalCount,
                    'per_page' => $perPage,
                ],
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Profit API Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $origin = $request->header('Origin', '*');
            return response()->json([
                'message' => 'Terjadi kesalahan saat memproses data profit: ' . $e->getMessage(),
                'error' => $e->getMessage()
            ], 500, [
                'Access-Control-Allow-Origin' => $origin,
                'Access-Control-Allow-Credentials' => 'true',
            ]);
        }
    }

    /**
     * Save/update auditor's harga modal and audit profit notes for a stock_out.
     */
    public function saveProfitData(Request $request, $stockOutId)
    {
        $stockOut = StockOut::findOrFail($stockOutId);
        $user = $request->user();

        $request->validate([
            'items_modal' => 'nullable|array',
            'notes' => 'nullable|string|max:2000',
        ]);

        $existingProfit = AuditProfit::where('stock_out_id', $stockOutId)->first();
        $itemsModal = $request->items_modal ?? ($existingProfit?->items_modal ?? []);

        // Filter out '__notes' if present in items_modal for modal calculation
        $numericItems = array_filter($itemsModal, function ($key) {
            return $key !== '__notes';
        }, ARRAY_FILTER_USE_KEY);
        $totalModal = !empty($numericItems) ? array_sum(array_map('floatval', $numericItems)) : (float)($existingProfit?->harga_modal ?? 0);

        if ($request->has('notes')) {
            $itemsModal['__notes'] = $request->notes;
        }

        $auditData = [
            'harga_modal' => $totalModal,
            'items_modal' => $itemsModal,
            'auditor_id' => $user->id,
        ];
        if ($request->has('notes')) {
            $auditData['notes'] = $request->notes;
        }

        $auditProfit = AuditProfit::updateOrCreate(
            ['stock_out_id' => $stockOutId],
            $auditData
        );

        $catLower = strtolower($stockOut->category ?? '');
        $dpVal = (float)($stockOut->dp_amount ?? 0);
        $paidVal = (float)($stockOut->paid_amount ?? 0);
        $sellVal = (float)($stockOut->selling_price ?? 0);

        if ($catLower === 'tukar_tambah') {
            $itemsTotal = 0;
            foreach ($stockOut->items as $item) {
                $itemsTotal += (float)(($item->pivot->selling_price > 0) ? $item->pivot->selling_price : (($item->selling_price > 0) ? $item->selling_price : ($item->product?->price ?? 0)));
            }
            if ($stockOut->non_hp_items && is_array($stockOut->non_hp_items)) {
                foreach ($stockOut->non_hp_items as $nhp) {
                    $itemsTotal += (float)(($nhp['selling_price'] ?? ($nhp['price'] ?? 0)) * ($nhp['quantity'] ?? 1));
                }
            }
            $effectiveSellingPrice = $itemsTotal > 0 ? $itemsTotal : $sellVal;
        } else {
            $effectiveSellingPrice = in_array($catLower, ['dp', 'pelunasan_dp'])
                ? ($paidVal > 0 ? $paidVal : ($dpVal > 0 ? $dpVal : $sellVal))
                : $sellVal;
        }

        $profit = $effectiveSellingPrice - $totalModal;

        \App\Support\RealtimeBroadcaster::emit('audit', 'updated', \App\Support\RealtimeBroadcaster::extractLocations($stockOut), ['stock_out_id' => $stockOut->id]);

        return response()->json([
            'message' => 'Data audit profit berhasil disimpan',
            'harga_modal' => $totalModal,
            'items_modal' => $itemsModal,
            'notes' => $auditProfit->notes ?? ($itemsModal['__notes'] ?? null),
            'profit' => $profit,
            'auditor_name' => $user->name,
            'audited_at' => $auditProfit->updated_at->toDateTimeString(),
        ]);
    }

    /**
     * Get audit checklist questions for profit category.
     * Merges answered (snapshotted) + current unanswered questions.
     */
    public function getProfitChecklist($stockOutId)
    {
        $stockOut = StockOut::findOrFail($stockOutId);

        $date = $stockOut->reporting_date ? \Carbon\Carbon::parse($stockOut->reporting_date) : \Carbon\Carbon::parse($stockOut->created_at);
        if (!$stockOut->reporting_date && $date->hour < 5) {
            $date->subDay();
        }
        $txDateTime = $date->startOfDay()->addDay()->addHours(5)->subSecond();

        $currentQuestions = Question::withTrashed()
            ->where('category', 'profit')
            ->where('created_at', '<=', $txDateTime)
            ->where(function ($q) use ($txDateTime) {
                $q->whereNull('deleted_at')
                    ->orWhere('deleted_at', '>', $txDateTime);
            })
            ->orderBy('id')
            ->get();
        $currentQuestionIds = $currentQuestions->pluck('id')->toArray();

        // Load all answers for this transaction with auditor
        $existingAnswers = AuditAnswer::with('auditor')->where('stock_out_id', $stockOutId)->get();

        $checklist = collect();
        $answeredQuestionIds = [];

        foreach ($existingAnswers as $ans) {
            $answeredQuestionIds[] = $ans->question_id;
            $auditor = $ans->auditor;
            $ansAuditorName = $auditor ? ($auditor->name ?? $auditor->full_name ?? $auditor->username) : null;
            $checklist->push([
                'question_id' => $ans->question_id,
                'content' => $ans->question_content ?? optional(Question::find($ans->question_id))->content ?? 'Pertanyaan dihapus',
                'answer' => (bool) $ans->answer,
                'notes' => $ans->notes,
                'answered_at' => $ans->updated_at?->toDateTimeString(),
                'auditor_name' => $ansAuditorName,
                'is_deleted' => $ans->question_id === null || !in_array($ans->question_id, $currentQuestionIds),
            ]);
        }

        // 2. Add current questions that haven't been answered yet,
        //    OR that were answered but the content has since been edited
        foreach ($currentQuestions as $q) {
            if (!in_array($q->id, $answeredQuestionIds)) {
                $checklist->push([
                    'question_id' => $q->id,
                    'content' => $q->content,
                    'answer' => null,
                    'notes' => null,
                    'answered_at' => null,
                    'auditor_name' => null,
                    'is_deleted' => false,
                ]);
            } else {
                $existingAns = $existingAnswers->firstWhere('question_id', $q->id);
                if ($existingAns && $existingAns->question_content && $existingAns->question_content !== $q->content) {
                    $checklist->push([
                        'question_id' => $q->id,
                        'content' => $q->content,
                        'answer' => null,
                        'notes' => null,
                        'answered_at' => null,
                        'auditor_name' => null,
                        'is_deleted' => false,
                    ]);
                    $checklist->transform(function ($item) use ($q, $existingAns) {
                        if ($item['question_id'] === $q->id && $item['content'] === $existingAns->question_content && $item['answer'] !== null) {
                            $item['is_deleted'] = true;
                        }
                        return $item;
                    });
                }
            }
        }

        $answeredCount = $existingAnswers->count();
        $yesCount = $existingAnswers->where('answer', true)->count();
        $totalQuestions = $checklist->count();
        
        // Ambil audit terakhir saja
        $latestAnswer = $existingAnswers->sortByDesc('updated_at')->first();
        $latestAuditor = $latestAnswer?->auditor;
        $latestAuditorName = $latestAuditor ? ($latestAuditor->name ?? $latestAuditor->full_name ?? $latestAuditor->username) : null;
        $latestAuditedAt = $latestAnswer?->updated_at ? \Carbon\Carbon::parse($latestAnswer->updated_at)->toDateTimeString() : null;

        return response()->json([
            'stock_out_id' => (int) $stockOutId,
            'category' => 'profit',
            'questions' => $checklist->values(),
            'total' => $totalQuestions,
            'answered' => $answeredCount,
            'yes_count' => $yesCount,
            'score' => $totalQuestions > 0 ? round(($yesCount / $totalQuestions) * 100) : 0,
            'audited_at' => $latestAuditedAt,
            'auditor_name' => $latestAuditorName,
            'audited_by' => $latestAuditorName,
            'notes' => $stockOut->notes,
            'stock_out_notes' => $stockOut->notes,
            'customer_name' => $stockOut->customer_name ?? $stockOut->receiver_name ?? '-',
            'receipt_id' => $stockOut->receipt_id,
        ]);
    }

    /**
     * Save profit checklist answers with notes and question content snapshot.
     */
    public function saveProfitChecklist(Request $request, $stockOutId)
    {
        $stockOut = StockOut::findOrFail($stockOutId);
        $user = $request->user();

        $request->validate([
            'answers' => 'required|array',
            'answers.*.question_id' => 'required|integer',
            'answers.*.answer' => 'required|boolean',
            'answers.*.notes' => 'nullable|string|max:1000',
            'answers.*.content' => 'nullable|string',
        ]);

        foreach ($request->answers as $item) {
            $question = Question::find($item['question_id']);
            $content = $item['content'] ?? ($question ? $question->content : null);

            AuditAnswer::updateOrCreate(
                [
                    'stock_out_id' => $stockOutId,
                    'question_id' => $item['question_id'],
                ],
                [
                    'answer' => $item['answer'],
                    'auditor_id' => $user->id,
                    'question_content' => $content,
                    'notes' => $item['notes'] ?? null,
                ]
            );
        }

        // Return updated score and latest auditor
        $allAnswers = AuditAnswer::with('auditor')->where('stock_out_id', $stockOutId)->get();
        $totalQuestions = $allAnswers->count();
        $yesCount = $allAnswers->where('answer', true)->count();
        $score = $totalQuestions > 0 ? round(($yesCount / $totalQuestions) * 100) : 0;
        $latestAnswer = $allAnswers->sortByDesc('updated_at')->first();
        $latestAuditor = $latestAnswer?->auditor ?? $user;
        $latestAuditorName = $latestAuditor ? ($latestAuditor->name ?? $latestAuditor->full_name ?? $latestAuditor->username) : null;
        $latestAuditedAt = $latestAnswer?->updated_at ? \Carbon\Carbon::parse($latestAnswer->updated_at)->toDateTimeString() : now()->toDateTimeString();

        \App\Support\RealtimeBroadcaster::emit('audit', 'updated', \App\Support\RealtimeBroadcaster::extractLocations($stockOut), ['stock_out_id' => $stockOut->id]);

        return response()->json([
            'message' => 'Checklist profit berhasil disimpan',
            'score' => $score,
            'answered' => $totalQuestions,
            'yes_count' => $yesCount,
            'total' => $totalQuestions,
            'audited_at' => $latestAuditedAt,
            'auditor_name' => $latestAuditorName,
            'audited_by' => $latestAuditorName,
        ]);
    }

    /**
     * Export Audit Sales data as Excel.
     */
    public function exportSales(Request $request)
    {
        $user = $request->user();
        $branchIds = $user->getAccessibleBranchIds();
        $onlineShopIds = $user->getAccessibleOnlineShopIds();
        $warehouseIds = $user->getAccessibleWarehouseIds();
        $distributorIds = $user->getAccessibleDistributorIds();

        if (empty($branchIds) && empty($onlineShopIds) && empty($warehouseIds) && empty($distributorIds)) {
            return response()->json(['error' => 'No access'], 403);
        }

        $logicalNow = now()->hour < 5 ? now()->subDay() : now();
        if ($request->query('period') === 'all' || $request->query('start_date') === 'all' || ($request->has('start_date') && empty($request->start_date) && $request->has('end_date') && empty($request->end_date))) {
            $startDate = '2000-01-01';
            $endDate = now()->toDateString();
        } else {
            $startDate = $request->start_date ?? $logicalNow->copy()->startOfMonth()->toDateString();
            $endDate = $request->end_date ?? $logicalNow->copy()->endOfMonth()->toDateString();
        }

        // Role-based Date Restriction (similar to sales() method)
        if (!$user->hasAnyRole(['audit', 'super_admin', 'admin_produk', 'leader', 'owner', 'analist', 'analis'])) {
            $today = $logicalNow->toDateString();
            $sixDaysAgo = $logicalNow->copy()->subDays(6)->toDateString();
            $startOfThisMonth = $logicalNow->copy()->startOfMonth()->toDateString();
            $startOfLastMonth = $logicalNow->copy()->subMonth()->startOfMonth()->toDateString();

            if ($startDate === $endDate) {
                if ($startDate < $sixDaysAgo) {
                    $startDate = $today;
                    $endDate = $today;
                }
            } else {
                if ($startDate < $startOfLastMonth) {
                    $startDate = $startOfThisMonth;
                    if ($endDate < $startOfThisMonth) {
                        $endDate = $logicalNow->copy()->endOfMonth()->toDateString();
                    }
                }
                if (date('Y', strtotime($startDate)) < $logicalNow->format('Y')) {
                    $startDate = $startOfThisMonth;
                }
            }
        }

        $branchId = $request->branch_id;
        $onlineShopId = $request->online_shop_id;

        try {
            $export = new \App\Exports\SalesExport($branchId, $onlineShopId, $startDate, $endDate, $user);

            $locationName = 'ALL';
            if ($branchId)
                $locationName = \App\Models\Branch::find($branchId)?->name ?? 'CABANG';
            elseif ($onlineShopId)
                $locationName = \App\Models\OnlineShop::find($onlineShopId)?->name ?? 'ONLINE';

            $filename = "LAPORAN_PENJUALAN_" . strtoupper(str_replace(' ', '_', $locationName)) . "_{$startDate}_SD_{$endDate}.xlsx";

            // Log Export
            \App\Models\ExportLog::create([
                'user_id' => $user->id,
                'report_name' => 'Laporan Penjualan',
                'filename' => $filename,
                'params' => $request->all()
            ]);

            $xlsxData = [];
            $xlsxData[] = $export->headings();

            $rows = $export->collection();
            foreach ($rows as $row) {
                $xlsxRow = [
                    $row['waktu'] ?? '',
                    $row['order_no'] ?? '',
                    $row['lokasi'] ?? '',
                    $row['user'] ?? '',
                    $row['customer'] ?? '',
                    ($row['whatsapp'] ?? '') . "\u{200B}",
                    $row['category'] ?? '',
                    $row['keterangan'] ?? '-',
                    $row['bundling'] ?? '-',
                    $row['produk_keluar'] ?? '',
                    str_replace("'", "", $row['imei_keluar'] ?? '') . "\u{200B}",
                    $row['qty_keluar'] ?? '',
                    $row['harga_satuan_keluar'] ?? '',
                    $row['harga_total_keluar'] ?? '',
                    $row['diskon_satuan_keluar'] ?? '',
                    $row['distributor_keluar'] ?? '',
                    $row['produk_masuk'] ?? '',
                    str_replace("'", "", $row['imei_masuk'] ?? '') . "\u{200B}",
                    $row['qty_masuk'] ?? '',
                    $row['harga_satuan_masuk'] ?? '',
                    $row['harga_total_masuk'] ?? '',
                    $row['distributor_masuk'] ?? '',
                    $row['in_tukar_tambah'] ?? ''
                ];

                if (isset($row['payment_details'])) {
                    foreach ($row['payment_details'] as $amt) {
                        // Keep empty string if explicitly requested to avoid showing 0
                        $xlsxRow[] = ($amt === '') ? '' : (float) $amt;
                    }
                }

                $xlsxRow = array_merge($xlsxRow, [
                    ($row['global_discount'] === '') ? '' : (float) ($row['global_discount'] ?? 0),
                    ($row['total_penjualan'] === '') ? '' : (float) ($row['total_penjualan'] ?? 0)
                ]);

                if (isset($export)) {
                    $pmMethods = $export->getPaymentMethods();
                    if (!empty($pmMethods)) {
                        foreach ($pmMethods as $pm) {
                            $val = $row['pisah_' . $pm->name] ?? '';
                            $xlsxRow[] = ($val === '') ? '' : (float) $val;
                        }
                    }
                }

                $xlsxRow = array_merge($xlsxRow, [
                    ($row['total_pengeluaran'] === '') ? '' : (float) ($row['total_pengeluaran'] ?? 0),
                    $row['status'] ?? '',
                    $row['auditor_profit'] ?? ''
                ]);

                // Inject metadata for zebra striping helper
                if (isset($row['__bg_striped'])) {
                    $xlsxRow['__bg_striped'] = $row['__bg_striped'];
                }

                $xlsxData[] = $xlsxRow;
            }

            // User explicitly requested a final total row at the bottom for Penjualan & Pengeluaran
            if (count($xlsxData) > 1) {
                $colCount = count($xlsxData[0]);
                $footerRow = array_fill(0, $colCount, '');
                $footerRow[0] = 'TOTAL AKHIR';

                // Start summation from column index 21 (first payment/money column) 
                // up to the second-to-last column (Total Pengeluaran). Skip the final Status column.
                // Recalibrated from index 20 up to 21 (+1 for added column: keterangan)
                $startSumCol = 21;
                $endSumCol = $colCount - 2;

                if ($endSumCol >= $startSumCol) {
                    // Initialize numerical slots with zero
                    for ($col = $startSumCol; $col <= $endSumCol; $col++) {
                        $footerRow[$col] = 0;
                    }
                    // Aggregate numerical sums from all data rows (skipping header row at index 0)
                    for ($rowIndex = 1; $rowIndex < count($xlsxData); $rowIndex++) {
                        for ($col = $startSumCol; $col <= $endSumCol; $col++) {
                            $val = $xlsxData[$rowIndex][$col] ?? 0;
                            $footerRow[$col] += is_numeric($val) ? (float) $val : 0;
                        }
                    }
                }

                // Append total summary to the spreadsheet dataset
                $xlsxData[] = $footerRow;
            }

            // Log Export
            \App\Models\ExportLog::create([
                'user_id' => $user->id,
                'report_name' => 'Laporan Penjualan (Excel)',
                'filename' => $filename,
                'params' => [
                    'branch_id' => $branchId,
                    'online_shop_id' => $onlineShopId,
                    'start_date' => $startDate,
                    'end_date' => $endDate
                ]
            ]);

            // Build Sheet 2: HP (IMEI items detail)
            // Striping per customer group (same order_no = same color)
            $imeiSheetData = [['Tanggal', 'Nama Customer', 'WhatsApp', 'Produk Keluar', 'IMEI', 'Uang Masuk', 'Uang Keluar']];
            $rows2 = $export->collection();

            // Group rows by order_no to combine multi-row transactions
            $groupedByOrder = [];
            foreach ($rows2 as $row) {
                $orderNo = $row['order_no'] ?? '';
                if (!$orderNo)
                    continue;
                $groupedByOrder[$orderNo][] = $row;
            }

            $imeiStriped = false;
            $imeiLastOrderNo = null;
            $combinedCategories = ['tukar_unit', 'tukar_tambah', 'downgrade', 'refund', 'angkat_barang'];

            foreach ($groupedByOrder as $orderNo => $orderRows) {
                $firstRow = $orderRows[0];
                $cat = strtolower($firstRow['category'] ?? '');

                // Collect all IMEI items (outgoing + incoming) for this transaction
                $outProducts = [];
                $inProducts = [];
                $outImeis = [];
                $inImeis = [];
                $outPrices = [];

                foreach ($orderRows as $row) {
                    $prodKeluar = $row['produk_keluar'] ?? '';
                    $imeiKeluar = str_replace("'", "", $row['imei_keluar'] ?? '');
                    $prodMasuk = $row['produk_masuk'] ?? '';
                    $imeiMasuk = str_replace("'", "", $row['imei_masuk'] ?? '');

                    // Only HP items (has real IMEI, length > 5, not just '-')
                    if ($prodKeluar && $imeiKeluar && $imeiKeluar !== '-' && strlen($imeiKeluar) > 5) {
                        $outProducts[] = $prodKeluar;
                        $outImeis[] = $imeiKeluar;
                        $outPrices[] = (float) ($row['harga_satuan_keluar'] ?? 0);
                    }
                    if ($prodMasuk && $imeiMasuk && $imeiMasuk !== '-' && strlen($imeiMasuk) > 5) {
                        $inProducts[] = $prodMasuk;
                        $inImeis[] = $imeiMasuk;
                    }
                }

                // Skip if no HP items at all
                if (empty($outImeis) && empty($inImeis))
                    continue;

                // Toggle stripe when order changes
                if ($orderNo !== $imeiLastOrderNo) {
                    $imeiStriped = !$imeiStriped;
                    $imeiLastOrderNo = $orderNo;
                }

                // Determine uang masuk / keluar
                $uangMasuk = '';
                $uangKeluar = '';
                if (in_array($cat, ['penjualan_store', 'penjualan_offline', 'penjualan_online_toko', 'penjualan', 'shopee', 'orderan_online', 'tukar_tambah', 'tukar_unit'])) {
                    $uangMasuk = (float) ($firstRow['total_penjualan'] ?? 0);
                } elseif (in_array($cat, ['downgrade'])) {
                    $uangKeluar = abs((float) ($firstRow['total_pengeluaran'] ?? 0));
                } elseif (in_array($cat, ['angkat_barang', 'refund'])) {
                    $uangKeluar = abs((float) ($firstRow['total_pengeluaran'] ?? 0));
                }

                if (in_array($cat, $combinedCategories)) {
                    // Combined format: CATEGORY Product_Out Product_In
                    $catLabel = strtoupper($cat);
                    $prodParts = [];
                    foreach ($outProducts as $p)
                        $prodParts[] = $p;
                    foreach ($inProducts as $p)
                        $prodParts[] = $p;
                    $combinedProd = $catLabel . ' ' . implode(' ', $prodParts);

                    // Combine IMEIs with out/in labels
                    $imeiParts = [];
                    foreach ($outImeis as $oi)
                        $imeiParts[] = $oi . ' out';
                    foreach ($inImeis as $ii)
                        $imeiParts[] = $ii . ' in';

                    $imeiRow = [
                        $firstRow['waktu'] ?? '',
                        $firstRow['customer'] ?? '',
                        ($firstRow['whatsapp'] ?? '') . "\u{200B}",
                        $combinedProd,
                        implode(' ', $imeiParts) . "\u{200B}",
                        $uangMasuk !== '' ? (float) $uangMasuk : '',
                        $uangKeluar !== '' ? (float) $uangKeluar : '',
                    ];
                    $imeiRow['__bg_striped'] = $imeiStriped;
                    $imeiSheetData[] = $imeiRow;
                } else {
                    // Normal sales (including bundling): one row per IMEI item with per-item price
                    foreach ($outImeis as $idx => $imei) {
                        $itemPrice = $outPrices[$idx] ?? 0;
                        $imeiRow = [
                            $firstRow['waktu'] ?? '',
                            $firstRow['customer'] ?? '',
                            ($firstRow['whatsapp'] ?? '') . "\u{200B}",
                            $outProducts[$idx] ?? '',
                            $imei . "\u{200B}",
                            $itemPrice > 0 ? (float) $itemPrice : '',
                            '',
                        ];
                        $imeiRow['__bg_striped'] = $imeiStriped;
                        $imeiSheetData[] = $imeiRow;
                    }
                }
            }

            // Add notes at the bottom of HP sheet (skip 2 rows, put in Nama Customer & WhatsApp columns)
            $imeiSheetData[] = ['', '', '', '', '', '', ''];
            $imeiSheetData[] = ['', '', '', '', '', '', ''];
            $imeiSheetData[] = ['', '* Untuk penjualan dan bundling yang tertera harga jual real nya', '', '', '', '', ''];
            $imeiSheetData[] = ['', '** Untuk tukar tambah yang tertera adalah harga jual barang yang keluar', '', '', '', '', ''];
            $imeiSheetData[] = ['', '*** Untuk tukar unit harga tertera nya "kosong"', '', '', '', '', ''];
            $imeiSheetData[] = ['', '**** Untuk refund dan angkat barang tertera di uang keluar', '', '', '', '', ''];
            $imeiSheetData[] = ['', '***** Untuk downgrade harga selisih refund yang tertera di uang keluar', '', '', '', '', ''];

            // Build Sheet 3: Non-HP items
            // Striping per customer group (same order_no = same color)
            $nonHpSheetData = [['Tanggal', 'Nama Customer', 'WhatsApp', 'Distributor', 'Produk Keluar', 'Qty', 'Harga Satuan', 'Total Penjualan']];
            $nhpStriped = false;
            $nhpLastOrderNo = null;
            foreach ($rows2 as $row) {
                $cat = strtolower($row['category'] ?? '');
                $prodKeluar = $row['produk_keluar'] ?? '';
                $imeiKeluar = str_replace("'", "", $row['imei_keluar'] ?? '');

                // Non-HP: has product but no IMEI
                if (!$prodKeluar || ($imeiKeluar && $imeiKeluar !== '-' && strlen($imeiKeluar) > 5))
                    continue;

                // Toggle stripe when order_no changes (new transaction/customer)
                $currentOrderNo = $row['order_no'] ?? '';
                if ($currentOrderNo !== $nhpLastOrderNo) {
                    $nhpStriped = !$nhpStriped;
                    $nhpLastOrderNo = $currentOrderNo;
                }

                $qty = $row['qty_keluar'] ?? 1;
                $hargaSatuan = (float) ($row['harga_satuan_keluar'] ?? 0);
                $totalNhp = $hargaSatuan * (int) $qty;

                $nhpRow = [
                    $row['waktu'] ?? '',
                    $row['customer'] ?? '',
                    ($row['whatsapp'] ?? '') . "\u{200B}",
                    $row['distributor_keluar'] ?? '',
                    $prodKeluar,
                    $qty,
                    $hargaSatuan,
                    $totalNhp,
                ];
                $nhpRow['__bg_striped'] = $nhpStriped;
                $nonHpSheetData[] = $nhpRow;
            }

            // Add notes at the bottom of Non-HP sheet (skip 2 rows, put in Nama Customer column)
            $nonHpSheetData[] = ['', '', '', '', '', '', '', ''];
            $nonHpSheetData[] = ['', '', '', '', '', '', '', ''];
            $nonHpSheetData[] = ['', '* Produk non HP yang tertera disini khusus yang terjual saja', '', '', '', '', '', ''];
            $nonHpSheetData[] = ['', '** Untuk transaksi barang masuk non HP dari refund dll bisa di lihat di sheet "Penjualan" untuk keterangan lebih lengkapnya', '', '', '', '', '', ''];

            // Build Sheet 4: Distributor (Pivot-like)
            $distributorSheetData = [];
            $pmMethods = $export->getPaymentMethods();
            $pmNames = [];
            $distHeaders = ['Label Baris'];
            foreach ($pmMethods as $pm) {
                $pmNames[] = $pm->name;
                $distHeaders[] = 'Jumlah dari Pisah ' . $pm->name;
            }
            $distributorSheetData[] = $distHeaders;

            $distStats = [];
            $distTotals = array_fill(0, count($pmNames), 0);

            // Re-use $rows (export collection)
            foreach ($rows as $row) {
                $distKeluar = trim($row['distributor_keluar'] ?? '');

                // Cek apakah baris ini memiliki pembayaran
                $hasPayment = false;
                foreach ($pmNames as $pmName) {
                    $val = $row['pisah_' . $pmName] ?? '';
                    if (is_numeric($val) && $val > 0) {
                        $hasPayment = true;
                        break;
                    }
                }

                if (!$hasPayment)
                    continue;

                if (empty($distKeluar)) {
                    $distKeluar = 'unknown';
                }

                if (!isset($distStats[$distKeluar])) {
                    $distStats[$distKeluar] = array_fill(0, count($pmNames), 0);
                }

                foreach ($pmNames as $idx => $pmName) {
                    $val = $row['pisah_' . $pmName] ?? '';
                    if (is_numeric($val) && $val > 0) {
                        $distStats[$distKeluar][$idx] += (float) $val;
                        $distTotals[$idx] += (float) $val;
                    }
                }
            }

            ksort($distStats);

            foreach ($distStats as $distName => $totals) {
                $distRow = [$distName];
                foreach ($totals as $val) {
                    $distRow[] = $val > 0 ? (float) $val : '';
                }
                $distributorSheetData[] = $distRow;
            }

            $footerRow = ['Total Keseluruhan'];
            foreach ($distTotals as $total) {
                $footerRow[] = $total > 0 ? (float) $total : '';
            }
            $distributorSheetData[] = $footerRow;

            return response((string) \App\Utils\SimpleXLSXGen::fromSheets([
                'Penjualan' => $xlsxData,
                'HP' => $imeiSheetData,
                'Non-HP' => $nonHpSheetData,
                'Distributor' => $distributorSheetData,
            ]), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
                'Cache-Control' => 'max-age=0',
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Export Sales Error: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);
            $origin = $request->header('Origin', '*');
            return response()->json(['message' => 'Export failed: ' . $e->getMessage()], 500, [
                'Access-Control-Allow-Origin' => $origin,
                'Access-Control-Allow-Credentials' => 'true',
            ]);
        }
    }

    public function exportProfitExcel(Request $request)
    {
        ini_set('memory_limit', '512M');
        set_time_limit(180);

        try {
            $user = $request->user();
            if (!$user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
            $userRoleNames = $user->roles ? $user->roles->pluck('name')->map('strtolower')->toArray() : [];
            $isGlobalRole = !empty(array_intersect($userRoleNames, ['super_admin', 'owner', 'analist', 'analis', 'developer', 'director', 'general_manager', 'regional_manager']));
            $isRestrictedRole = !empty(array_intersect($userRoleNames, ['leader', 'audit'])) && !$isGlobalRole;

            $branchIds = $user->getAccessibleBranchIds();
            $onlineShopIds = $user->getAccessibleOnlineShopIds();
            $warehouseIds = $user->getAccessibleWarehouseIds();
            $distributorIds = $user->getAccessibleDistributorIds();

            if ($isRestrictedRole && empty($branchIds) && empty($onlineShopIds)) {
                return response()->json(['message' => 'No access'], 403);
            }

            $logicalNow = now()->hour < 5 ? now()->subDay() : now();
            if ($request->query('period') === 'all' || $request->query('start_date') === 'all' || ($request->has('start_date') && empty($request->start_date) && $request->has('end_date') && empty($request->end_date))) {
                $startDate = '2000-01-01';
                $endDate = now()->toDateString();
            } else {
                $startDate = $request->start_date ?? $logicalNow->copy()->startOfMonth()->toDateString();
                $endDate = $request->end_date ?? $logicalNow->copy()->endOfMonth()->toDateString();
            }

            if (!$user->hasAnyRole(['audit', 'super_admin', 'admin_produk', 'leader', 'owner', 'analist', 'analis'])) {
                $today = $logicalNow->toDateString();
                $sixDaysAgo = $logicalNow->copy()->subDays(6)->toDateString();
                $startOfThisMonth = $logicalNow->copy()->startOfMonth()->toDateString();
                $startOfLastMonth = $logicalNow->copy()->subMonth()->startOfMonth()->toDateString();

                if ($startDate === $endDate) {
                    if ($startDate < $sixDaysAgo) {
                        $startDate = $today;
                        $endDate = $today;
                    }
                } else {
                    if ($startDate < $startOfLastMonth) {
                        $startDate = $startOfThisMonth;
                        if ($endDate < $startOfThisMonth) {
                            $endDate = $logicalNow->copy()->endOfMonth()->toDateString();
                        }
                    }
                    if (date('Y', strtotime($startDate)) < $logicalNow->format('Y')) {
                        $startDate = $startOfThisMonth;
                    }
                }
            }

            $requestedBranchId = $request->branch_id;
            $requestedOnlineShopId = $request->online_shop_id;
            $requestedWarehouseId = $request->warehouse_id;
            $requestedDistributorId = $request->distributor_id;

            // Fallback: If ID is not numeric, it might be a name
            if ($requestedBranchId && !is_numeric($requestedBranchId) && $requestedBranchId !== 'all') {
                $foundBranch = Branch::where('name', 'ilike', '%' . $requestedBranchId . '%')->first();
                $requestedBranchId = $foundBranch ? $foundBranch->id : null;
            }
            if ($requestedOnlineShopId && !is_numeric($requestedOnlineShopId) && $requestedOnlineShopId !== 'all') {
                $foundOs = OnlineShop::where('name', 'ilike', '%' . $requestedOnlineShopId . '%')->first();
                $requestedOnlineShopId = $foundOs ? $foundOs->id : null;
            }
            if ($requestedWarehouseId && !is_numeric($requestedWarehouseId) && $requestedWarehouseId !== 'all') {
                $foundWarehouse = Warehouse::where('name', 'ilike', '%' . $requestedWarehouseId . '%')->first();
                $requestedWarehouseId = $foundWarehouse ? $foundWarehouse->id : null;
            }
            if ($requestedDistributorId && !is_numeric($requestedDistributorId) && $requestedDistributorId !== 'all') {
                $foundDistributor = Distributor::where('name', 'ilike', '%' . $requestedDistributorId . '%')->first();
                $requestedDistributorId = $foundDistributor ? $foundDistributor->id : null;
            }

            // Enforce restriction for Leader & Audit: strictly allow only their assigned branches/shops
            if ($isRestrictedRole) {
                if ($requestedBranchId && $requestedBranchId !== 'all') {
                    if (!in_array((int)$requestedBranchId, array_map('intval', $branchIds))) {
                        $requestedBranchId = !empty($branchIds) ? $branchIds[0] : null;
                    }
                }
                if ($requestedOnlineShopId && $requestedOnlineShopId !== 'all') {
                    if (!in_array((int)$requestedOnlineShopId, array_map('intval', $onlineShopIds))) {
                        $requestedOnlineShopId = !empty($onlineShopIds) ? $onlineShopIds[0] : null;
                    }
                }
            }

            $salesCategories = ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'pos', 'sale', 'bundling', 'dp', 'pelunasan_dp', 'tukar_tambah'];

            $branches = Branch::all()->keyBy('id');
            $onlineShops = OnlineShop::all()->keyBy('id');

            // ProductPrice lookup for waterfall
            $allProductPrices = ProductPrice::with(['productType.brand'])->get();
            $priceLookupFull = [];
            $priceLookupNameStorage = [];
            $priceLookupNameCondition = [];
            $priceLookupNameOnly = [];

            $normalizeStr = function ($str) {
                if (!$str) return '';
                $s = strtolower(trim($str));
                return preg_replace('/[^a-z0-9]/', '', $s);
            };

            $normStorage = function ($str) {
                if (!$str) return '';
                $s = strtolower(trim($str));
                $s = preg_replace('/\s+/', '', $s);
                if (is_numeric($s)) $s .= 'gb';
                return $s;
            };

            foreach ($allProductPrices as $pp) {
                $cost = (float) $pp->cost_price;
                if ($cost <= 0) continue;

                $brandNorm = $normalizeStr($pp->productType?->brand?->name ?? '');
                $typeNorm = $normalizeStr($pp->productType?->name ?? '');
                $storageNorm = $normStorage($pp->storage ?? $pp->productType?->storage ?? '');
                $condNorm = strtolower($pp->condition ?? 'second');
                if ($condNorm === 'ex_ibox') $condNorm = 'second';

                if ($typeNorm) {
                    if ($brandNorm && $storageNorm) {
                        $priceLookupFull[$brandNorm . '|' . $typeNorm . '|' . $storageNorm . '|' . $condNorm] = $cost;
                    }
                    if ($storageNorm) {
                        $priceLookupNameStorage[$typeNorm . '|' . $storageNorm . '|' . $condNorm] = $cost;
                        $priceLookupNameStorage[$typeNorm . '|' . $storageNorm] = $cost;
                    }
                    $priceLookupNameCondition[$typeNorm . '|' . $condNorm] = $cost;
                    if (!isset($priceLookupNameOnly[$typeNorm])) {
                        $priceLookupNameOnly[$typeNorm] = $cost;
                    }
                }
            }

            $findAdminCost = function ($brand, $name, $storage, $condition) use (
                $priceLookupFull, $priceLookupNameStorage, $priceLookupNameCondition, $priceLookupNameOnly,
                $normalizeStr, $normStorage
            ) {
                $brandNorm = $normalizeStr($brand);
                $typeNorm = $normalizeStr($name);
                $storageNorm = $normStorage($storage);
                $condNorm = strtolower($condition ?: 'second');
                if ($condNorm === 'ex_ibox') $condNorm = 'second';

                if (!$storageNorm && preg_match('/(\d+)\s*(gb|tb)/i', $name, $matches)) {
                    $storageNorm = strtolower($matches[1] . $matches[2]);
                    $cleanName = preg_replace('/(\d+)\s*(gb|tb)/i', '', $name);
                    $cleanTypeNorm = $normalizeStr($cleanName);
                    if ($cleanTypeNorm) {
                        $k = $cleanTypeNorm . '|' . $storageNorm . '|' . $condNorm;
                        if (isset($priceLookupNameStorage[$k])) return $priceLookupNameStorage[$k];
                        $k2 = $cleanTypeNorm . '|' . $storageNorm;
                        if (isset($priceLookupNameStorage[$k2])) return $priceLookupNameStorage[$k2];
                    }
                }

                if ($brandNorm && $typeNorm && $storageNorm) {
                    $k = $brandNorm . '|' . $typeNorm . '|' . $storageNorm . '|' . $condNorm;
                    if (isset($priceLookupFull[$k])) return $priceLookupFull[$k];
                }

                if ($typeNorm && $storageNorm) {
                    $k = $typeNorm . '|' . $storageNorm . '|' . $condNorm;
                    if (isset($priceLookupNameStorage[$k])) return $priceLookupNameStorage[$k];
                    $k2 = $typeNorm . '|' . $storageNorm;
                    if (isset($priceLookupNameStorage[$k2])) return $priceLookupNameStorage[$k2];
                }

                if ($typeNorm) {
                    $k = $typeNorm . '|' . $condNorm;
                    if (isset($priceLookupNameCondition[$k])) return $priceLookupNameCondition[$k];
                    if (isset($priceLookupNameOnly[$typeNorm])) return $priceLookupNameOnly[$typeNorm];
                }

                return 0;
            };

            $query = StockOut::with([
                'items.product.brandRelation', 
                'items.distributor', 
                'nonHpItems.product.brandRelation', 
                'nonHpItems.distributor', 
                'user.branch', 
                'user.onlineShop', 
                'inventoryUser.branch', 
                'inventoryUser.onlineShop', 
                'branch', 
                'onlineShop', 
                'auditAnswers', 
                'auditProfit.auditor', 
                'parentDp'
            ])
                ->whereIn('category', $salesCategories)
                ->whereNotIn('category', ['downgrade', 'cancel_penjualan'])
                ->where(function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('reporting_date', [$startDate, $endDate])
                        ->orWhere(function ($sq) use ($startDate, $endDate) {
                            $sq->whereNull('reporting_date')
                                ->whereBetween('created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
                        });
                });

            // Common scope query applicator (identical to profit() method)
            $applyExportAccessScope = function ($q) use (
                $branchIds, $onlineShopIds, $warehouseIds, $distributorIds,
                $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId,
                $isGlobalRole, $isRestrictedRole
            ) {
                if ($requestedBranchId && $requestedBranchId !== 'all') {
                    $q->where(function ($sq) use ($requestedBranchId) {
                        $sq->where('stock_outs.branch_id', $requestedBranchId)
                            ->orWhere(function ($fallbackQ) use ($requestedBranchId) {
                                $fallbackQ->whereNull('stock_outs.branch_id')
                                    ->whereExists(function ($uq) use ($requestedBranchId) {
                                        $uq->select(DB::raw(1))->from('users')
                                            ->whereRaw('(users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id)')
                                            ->where('users.branch_id', $requestedBranchId);
                                    });
                            });
                    });
                } elseif ($requestedOnlineShopId && $requestedOnlineShopId !== 'all') {
                    $q->where(function ($sq) use ($requestedOnlineShopId) {
                        $sq->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                            ->orWhere(function ($fallbackQ) use ($requestedOnlineShopId) {
                                $fallbackQ->whereNull('stock_outs.online_shop_id')
                                    ->whereExists(function ($uq) use ($requestedOnlineShopId) {
                                        $uq->select(DB::raw(1))->from('users')
                                            ->whereRaw('(users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id)')
                                            ->where('users.online_shop_id', $requestedOnlineShopId);
                                    });
                            });
                    });
                } elseif ($requestedWarehouseId && $requestedWarehouseId !== 'all') {
                    $q->where(function ($sq) use ($requestedWarehouseId) {
                        $sq->where('stock_outs.warehouse_id', $requestedWarehouseId)
                            ->orWhere(function ($fallbackQ) use ($requestedWarehouseId) {
                                $fallbackQ->whereNull('stock_outs.warehouse_id')
                                    ->whereExists(function ($uq) use ($requestedWarehouseId) {
                                        $uq->select(DB::raw(1))->from('users')
                                            ->whereRaw('(users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id)')
                                            ->where('users.warehouse_id', $requestedWarehouseId);
                                    });
                            });
                    });
                } elseif ($requestedDistributorId && $requestedDistributorId !== 'all') {
                    $q->where(function ($sub) use ($requestedDistributorId) {
                        $sub->whereHas('user', fn($uq) => $uq->where('distributor_id', $requestedDistributorId))
                            ->orWhereHas('items', fn($iq) => $iq->where('product_details.distributor_id', $requestedDistributorId))
                            ->orWhereHas('nonHpItems', fn($nq) => $nq->where('stock_out_non_hp_items.distributor_id', $requestedDistributorId));
                    });
                } elseif ($isRestrictedRole) {
                    $q->where(function ($sub) use ($branchIds, $onlineShopIds) {
                        $hasAny = false;
                        if (!empty($branchIds)) {
                            $hasAny = true;
                            $sub->orWhereIn('stock_outs.branch_id', $branchIds)
                                ->orWhere(function ($fallbackQ) use ($branchIds) {
                                    $fallbackQ->whereNull('stock_outs.branch_id')
                                        ->whereExists(function ($uq) use ($branchIds) {
                                            $uq->select(DB::raw(1))->from('users')
                                                ->whereRaw('(users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id)')
                                                ->whereIn('users.branch_id', $branchIds);
                                        });
                                });
                        }
                        if (!empty($onlineShopIds)) {
                            $hasAny = true;
                            $sub->orWhereIn('stock_outs.online_shop_id', $onlineShopIds)
                                ->orWhere(function ($fallbackQ) use ($onlineShopIds) {
                                    $fallbackQ->whereNull('stock_outs.online_shop_id')
                                        ->whereExists(function ($uq) use ($onlineShopIds) {
                                            $uq->select(DB::raw(1))->from('users')
                                                ->whereRaw('(users.id = stock_outs.user_id OR users.id = stock_outs.inventory_user_id)')
                                                ->whereIn('users.online_shop_id', $onlineShopIds);
                                        });
                                });
                        }
                        if (!$hasAny) {
                            $sub->whereRaw('1=0');
                        }
                    });
                }
            };

            $applyExportAccessScope($query);

            // Category filter
            if ($request->category && $request->category !== 'all') {
                if (in_array($request->category, ['downgrade', 'cancel_penjualan'])) {
                    $query->whereRaw('1=0');
                } elseif ($request->category === 'orderan_online') {
                    $query->whereIn('category', ['shopee', 'orderan_online']);
                } else {
                    $query->where('category', $request->category);
                }
            }

            // Search filter
            if ($request->search) {
                $term = trim($request->search);
                $query->where(function ($q) use ($term) {
                    $q->where('receipt_id', 'ilike', "%{$term}%")
                        ->orWhere('customer_name', 'ilike', "%{$term}%")
                        ->orWhere('receiver_name', 'ilike', "%{$term}%")
                        ->orWhere('customer_phone', 'ilike', "%{$term}%")
                        ->orWhere('notes', 'ilike', "%{$term}%")
                        ->orWhereHas('items', function ($iq) use ($term) {
                            $iq->where('imei', 'ilike', "%{$term}%")
                                ->orWhereHas('product', fn($pq) => $pq->where('name', 'ilike', "%{$term}%"));
                        });
                });
            }

            // Tab filter (hp / non_hp)
            if ($request->tab && $request->tab !== 'all') {
                if ($request->tab === 'hp') {
                    $query->whereHas('items');
                } elseif ($request->tab === 'non_hp') {
                    $query->whereHas('nonHpItems');
                }
            }

            $transactions = $query->orderBy('reporting_date', 'desc')->orderBy('created_at', 'desc')->get();

            $headers = [
                'No',
                'Tanggal Transaksi',
                'No Pesanan',
                'Outlet / Lokasi',
                'Customer Service',
                'Nama Pelanggan',
                'No Telepon Pelanggan',
                'Kategori',
                'Tipe Item',
                'Brand',
                'Nama Barang',
                'IMEI',
                'Kondisi',
                'Sumber Masuk',
                'Distributor',
                'Qty',
                'Harga Jual (Rp)',
                'Modal Default / Sistem (Rp)',
                'Modal Audit (Rp)',
                'Profit Sistem (Rp)',
                'Profit Audit (Rp)',
                'Status Audit',
                'Nama Auditor',
                'Waktu Audit',
                'Catatan Audit Profit',
                'Catatan Transaksi / Kasir',
                'DP Awal (Rp)'
            ];

            $excelRows = [$headers];
            $rowNo = 1;

            $totalQty = 0;
            $totalJual = 0;
            $totalModalSistem = 0;
            $totalModalAudit = 0;
            $totalProfitSistem = 0;
            $totalProfitAudit = 0;

            foreach ($transactions as $trx) {
                $savedProfit = $trx->auditProfit;
                $answers = $trx->auditAnswers ?? collect();
                $hasScore = $trx->audit_score !== null;
                $hasAnswers = $answers->isNotEmpty();
                $hasAuditor = !empty($trx->latest_auditor_name);
                $hasAuditedAt = !empty($trx->audited_at);
                $hasSavedProfit = ($savedProfit !== null);
                $isAudited = $hasSavedProfit || $hasScore || $hasAnswers || $hasAuditor || $hasAuditedAt;

                $auditorName = $savedProfit?->auditor?->name ?? $trx->latest_auditor_name ?? ($answers->first()?->auditor?->name ?? '-');
                $auditedAtStr = $savedProfit?->updated_at 
                    ? ($savedProfit->updated_at instanceof \DateTimeInterface ? $savedProfit->updated_at->toDateTimeString() : (string)$savedProfit->updated_at)
                    : ($trx->audited_at ? ($trx->audited_at instanceof \DateTimeInterface ? $trx->audited_at->toDateTimeString() : (string)$trx->audited_at) : '-');

                // Audit Status Filter
                if ($request->audit_status === 'sudah' && !$isAudited) continue;
                if ($request->audit_status === 'belum' && $isAudited) continue;

                // Parent DP
                $prevDpAmount = 0;
                if ($trx->category === 'pelunasan_dp') {
                    static $exportParentDpCache = [];
                    if ($trx->parentDp) {
                        $prevDpAmount = (float) ($trx->parentDp->dp_amount ?: $trx->parentDp->paid_amount ?: $trx->parentDp->selling_price ?: 0);
                    } elseif ($trx->parent_dp_id) {
                        if (!array_key_exists($trx->parent_dp_id, $exportParentDpCache)) {
                            $exportParentDpCache[$trx->parent_dp_id] = StockOut::find($trx->parent_dp_id);
                        }
                        $parent = $exportParentDpCache[$trx->parent_dp_id];
                        if ($parent) {
                            $prevDpAmount = (float) ($parent->dp_amount ?: $parent->paid_amount ?: $parent->selling_price ?: 0);
                        }
                    }
                    if (!$prevDpAmount && (float)($trx->dp_amount ?? 0) > 0) {
                        $prevDpAmount = (float) $trx->dp_amount;
                    }
                }

                // Outlet
                $sourceUser = $trx->inventoryUser ?? $trx->user;
                $outletName = 'APEX POS';
                if ($trx->branch_id && isset($branches[$trx->branch_id])) {
                    $outletName = $branches[$trx->branch_id]->name;
                } elseif ($trx->online_shop_id && isset($onlineShops[$trx->online_shop_id])) {
                    $outletName = $onlineShops[$trx->online_shop_id]->name;
                } elseif ($sourceUser) {
                    if ($sourceUser->branch_id && isset($branches[$sourceUser->branch_id]))
                        $outletName = $branches[$sourceUser->branch_id]->name;
                    elseif ($sourceUser->online_shop_id && isset($onlineShops[$sourceUser->online_shop_id]))
                        $outletName = $onlineShops[$sourceUser->online_shop_id]->name;
                }

                $catLower = strtolower($trx->category);
                $isNormalSales = in_array($catLower, ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'pos', 'sale', 'bundling', 'dp', 'pelunasan_dp']);
                $dbSellingPrice = in_array($catLower, ['dp', 'pelunasan_dp']) ? (float) ($trx->paid_amount ?? 0) : (float) ($trx->selling_price ?? 0);
                $spTotal = 0;
                if ($trx->split_payments) {
                    $sData = is_string($trx->split_payments) ? json_decode($trx->split_payments, true) : $trx->split_payments;
                    if (is_array($sData)) {
                        foreach ($sData as $sp) {
                            $spTotal += abs((float) ($sp['amount'] ?? 0));
                        }
                    }
                }
                $targetTrxOmset = ($spTotal > 0) ? $spTotal : $dbSellingPrice;

                // Build details
                $details = [];
                $trxItemsTotal = 0;
                $nonHpItemsData = [];
                $nonHpTotal = 0;

                $jsonItems = $trx->non_hp_items;
                if (is_array($jsonItems) && count($jsonItems) > 0) {
                    $productMap = $trx->nonHpItems->pluck('product', 'product_id');
                    foreach ($jsonItems as $idx => $itemData) {
                        $product = $productMap[$itemData['product_id'] ?? null] ?? null;
                        $basePrice = (float) ($itemData['selling_price'] ?? ($itemData['price'] ?? ($product?->price ?? 0)));
                        $qty = (int) ($itemData['quantity'] ?? 1);
                        $nonHpTotal += ($basePrice * $qty);

                        $rawNotes = (string) ($itemData['bundle_name'] ?? ($itemData['notes'] ?? ''));
                        $isBundle = str_contains(strtolower($rawNotes), 'paket') || str_contains(strtolower($rawNotes), 'bundle');
                        $bundleName = $isBundle ? trim(str_replace(['📦', 'paket bundling:', 'Paket Bundling:', 'paket promo:', 'Paket Promo:'], '', $rawNotes)) : null;

                        $nonHpItemsData[] = [
                            'id' => 'nonhp_json_' . $idx,
                            'name' => $product ? $product->name : ($itemData['product_name'] ?? 'Item Non-HP'),
                            'qty' => $qty,
                            'base_price' => $basePrice,
                            'brand' => $product?->brand ?? $product?->brandRelation?->name ?? '-',
                            'type' => 'Non-HP',
                            'imei' => '-',
                            'storage' => null,
                            'condition' => 'new',
                            'distributor' => '-',
                            'raw_cost_price' => (float) ($product?->cost_price ?? 0),
                            'source_label' => 'In Store',
                            'source_type' => 'store',
                            'bundle_name' => $bundleName ? ('Paket Promo: ' . ltrim($bundleName, ': ')) : null,
                        ];
                    }
                } else {
                    foreach ($trx->nonHpItems as $nhp) {
                        $basePrice = (float) (($nhp->selling_price > 0) ? $nhp->selling_price : ($nhp->product?->price ?? 0));
                        $qty = (int) ($nhp->quantity ?? 1);
                        $nonHpTotal += ($basePrice * $qty);

                        $rawNotes = (string) ($nhp->notes ?? '');
                        $isBundle = str_contains(strtolower($rawNotes), 'paket') || str_contains(strtolower($rawNotes), 'bundle');
                        $bundleName = $isBundle ? trim(str_replace(['📦', 'paket bundling:', 'Paket Bundling:', 'paket promo:', 'Paket Promo:'], '', $rawNotes)) : null;

                        $nonHpItemsData[] = [
                            'id' => 'nonhp_' . $nhp->id,
                            'name' => $nhp->product?->name ?? 'Unknown Item',
                            'qty' => $qty,
                            'base_price' => $basePrice,
                            'brand' => $nhp->product?->brand ?? $nhp->product?->brandRelation?->name ?? '-',
                            'type' => 'Non-HP',
                            'imei' => '-',
                            'storage' => null,
                            'condition' => 'new',
                            'distributor' => $nhp->distributor?->name ?? '-',
                            'raw_cost_price' => (float) ($nhp->product?->cost_price ?? 0),
                            'source_label' => 'In Store',
                            'source_type' => 'store',
                            'bundle_name' => $bundleName ? ('Paket Promo: ' . ltrim($bundleName, ': ')) : null,
                        ];
                    }
                }

                $hpItemsData = [];
                $hpBaseTotal = 0;
                foreach ($trx->items as $item) {
                    $basePrice = (float) (($item->pivot->selling_price > 0) ? $item->pivot->selling_price : (($item->selling_price > 0) ? $item->selling_price : ($item->product?->price ?? 0)));
                    $hpBaseTotal += $basePrice;

                    $rawNotes = (string) ($item->notes ?? '');
                    $pivotNotes = (string) ($item->pivot->notes ?? '');
                    $cleanNotes = preg_replace('/keluar\s+melalui[^\r\n]*/i', '', $rawNotes);
                    $cleanNotes = preg_replace('/batal\s+(transaksi|angkat\s+barang)[^\r\n]*/i', '', $cleanNotes);
                    $inNotesLower = strtolower(trim($cleanNotes));
                    $suppLower = strtolower(trim((string) ($item->supplier_name ?? '')));

                    $sourceType = 'store';
                    $sourceLabel = 'In Store';
                    if ($item->trade_in_id || str_contains($suppLower, 'trade-in') || str_contains($suppLower, 'trade in') || str_contains($suppLower, 'angkat barang') || str_contains($inNotesLower, 'angkat barang')) {
                        $sourceType = 'angkat_barang';
                        $sourceLabel = 'In Angkat Barang';
                    } elseif ($item->refund_id || str_contains($suppLower, 'refund') || str_contains($inNotesLower, 'refund')) {
                        $sourceType = 'refund';
                        $sourceLabel = 'In Refund';
                    } elseif ($item->tukar_tambah_id || str_contains($suppLower, 'tukar tambah') || str_contains($inNotesLower, 'tukar tambah')) {
                        $sourceType = 'tukar_tambah';
                        $sourceLabel = 'In Tukar Tambah';
                    } elseif ($item->downgrade_id || str_contains($suppLower, 'downgrade') || str_contains($inNotesLower, 'downgrade')) {
                        $sourceType = 'downgrade';
                        $sourceLabel = 'In Downgrade';
                    } elseif ($item->unit_exchange_id || str_contains($suppLower, 'tukar unit') || str_contains($inNotesLower, 'tukar unit')) {
                        $sourceType = 'tukar_unit';
                        $sourceLabel = 'In Tukar Unit';
                    }

                    $bundleNotes = $pivotNotes ?: $rawNotes;
                    $isBundle = str_contains(strtolower($bundleNotes), 'paket') || str_contains(strtolower($bundleNotes), 'bundle');
                    $bundleName = $isBundle ? trim(str_replace(['📦', 'paket bundling:', 'Paket Bundling:', 'paket promo:', 'Paket Promo:'], '', $bundleNotes)) : null;

                    $hpItemsData[] = [
                        'id' => 'hp_' . $item->id,
                        'name' => $item->product?->name ?? 'Unknown HP',
                        'qty' => 1,
                        'base_price' => $basePrice,
                        'brand' => $item->product?->brand ?? $item->product?->brandRelation?->name ?? '-',
                        'type' => 'HP',
                        'imei' => $item->imei ?? '-',
                        'storage' => $item->storage ?? null,
                        'color' => $item->color ?? null,
                        'condition' => strtolower(trim((string) ($item->condition ?? 'second'))),
                        'distributor' => $item->distributor?->name ?? ($item->supplier_name ?: '-'),
                        'raw_cost_price' => (float) ($item->cost_price ?? 0),
                        'source_label' => $sourceLabel,
                        'source_type' => $sourceType,
                        'bundle_name' => $bundleName ? ('Paket Promo: ' . ltrim($bundleName, ': ')) : null,
                    ];
                }

                $hpCount = count($hpItemsData);

                // Price Allocation:
                // Non-HP items maintain exact base prices (e.g. charger 100k stays 100k)
                // Any bundle or transaction difference is cleanly absorbed by HP unit(s)
                if ($hpCount > 0) {
                    $remainingHpOmset = ($isNormalSales && $targetTrxOmset > 0) ? max(0, $targetTrxOmset - $nonHpTotal) : $hpBaseTotal;

                    if ($hpCount === 1) {
                        $hpItemsData[0]['final_price'] = ($isNormalSales && $targetTrxOmset > 0) ? $remainingHpOmset : $hpItemsData[0]['base_price'];
                    } else {
                        $allocatedSoFar = 0;
                        foreach ($hpItemsData as $hIdx => &$hData) {
                            if ($hIdx === $hpCount - 1) {
                                $hData['final_price'] = max(0, $remainingHpOmset - $allocatedSoFar);
                            } else {
                                $ratio = ($hpBaseTotal > 0) ? ($hData['base_price'] / $hpBaseTotal) : (1 / $hpCount);
                                $allocated = round($remainingHpOmset * $ratio);
                                $hData['final_price'] = $allocated;
                                $allocatedSoFar += $allocated;
                            }
                        }
                        unset($hData);
                    }

                    foreach ($nonHpItemsData as &$nhpData) {
                        $nhpData['final_price'] = $nhpData['base_price'];
                    }
                    unset($nhpData);
                } else {
                    if ($isNormalSales && $nonHpTotal > 0 && $targetTrxOmset > 0 && round($nonHpTotal) != round($targetTrxOmset)) {
                        $allocatedSoFar = 0;
                        $totalNhp = count($nonHpItemsData);
                        foreach ($nonHpItemsData as $nIdx => &$nhpData) {
                            if ($nIdx === $totalNhp - 1) {
                                $rem = max(0, $targetTrxOmset - $allocatedSoFar);
                                $nhpData['final_price'] = round($rem / max(1, $nhpData['qty']));
                            } else {
                                $ratio = ($nhpData['base_price'] * $nhpData['qty']) / $nonHpTotal;
                                $allocated = round($targetTrxOmset * $ratio);
                                $nhpData['final_price'] = round($allocated / max(1, $nhpData['qty']));
                                $allocatedSoFar += ($nhpData['final_price'] * $nhpData['qty']);
                            }
                        }
                        unset($nhpData);
                    } else {
                        foreach ($nonHpItemsData as &$nhpData) {
                            $nhpData['final_price'] = $nhpData['base_price'];
                        }
                        unset($nhpData);
                    }
                }

                // Push HP Items
                foreach ($hpItemsData as $hData) {
                    $details[] = [
                        'id' => $hData['id'],
                        'name' => $hData['name'],
                        'qty' => $hData['qty'],
                        'price' => (float) round($hData['final_price']),
                        'brand' => $hData['brand'],
                        'type' => $hData['type'],
                        'imei' => $hData['imei'],
                        'storage' => $hData['storage'],
                        'color' => $hData['color'] ?? null,
                        'condition' => $hData['condition'],
                        'distributor' => $hData['distributor'],
                        'raw_cost_price' => $hData['raw_cost_price'],
                        'source_label' => $hData['source_label'],
                        'source_type' => $hData['source_type'],
                        'bundle_name' => $hData['bundle_name'],
                    ];
                }

                // Push Non-HP Items
                foreach ($nonHpItemsData as $nhpData) {
                    $details[] = [
                        'id' => $nhpData['id'],
                        'name' => $nhpData['name'],
                        'qty' => $nhpData['qty'],
                        'price' => (float) round($nhpData['final_price']),
                        'brand' => $nhpData['brand'],
                        'type' => 'Non-HP',
                        'imei' => '-',
                        'storage' => null,
                        'condition' => 'new',
                        'distributor' => $nhpData['distributor'],
                        'raw_cost_price' => $nhpData['raw_cost_price'],
                        'source_label' => 'In Store',
                        'source_type' => 'store',
                        'bundle_name' => $nhpData['bundle_name'],
                    ];
                }

                // Fallback for DP transactions without items
                if (empty($details) && $catLower === 'dp') {
                    $noteParts = explode("\n", $trx->notes ?? '', 2);
                    $productNameStr = trim($noteParts[0] ?? '');
                    $itemName = (!$productNameStr || strtolower($productNameStr) === 'dp') ? "DP : " . ($trx->customer_name ?? '') : $productNameStr;
                    $details[] = [
                        'id' => 'dp_' . $trx->id,
                        'name' => $itemName,
                        'qty' => 1,
                        'price' => $targetTrxOmset,
                        'brand' => '-',
                        'type' => 'DP',
                        'imei' => '-',
                        'storage' => null,
                        'condition' => '-',
                        'distributor' => '-',
                        'raw_cost_price' => 0,
                        'source_label' => 'In Store',
                        'source_type' => 'store',
                    ];
                } elseif (empty($details) && $catLower === 'refund_dp') {
                    $noteParts = explode("\n", $trx->notes ?? '', 2);
                    $productNameStr = trim($noteParts[0] ?? '');
                    $itemName = "Refund DP: " . ($productNameStr ?: ($trx->customer_name ?: ''));
                    $dpAmt = (float) ($trx->dp_amount ?? 0);
                    $paidAmt = (float) ($trx->paid_amount ?? 0);
                    $sellAmt = (float) ($trx->selling_price ?? 0);
                    $finalItemPrice = $targetTrxOmset > 0 ? $targetTrxOmset : ($dpAmt > 0 ? $dpAmt : ($paidAmt > 0 ? $paidAmt : $sellAmt));
                    $details[] = [
                        'id' => 'refund_dp_' . $trx->id,
                        'name' => $itemName,
                        'qty' => 1,
                        'price' => -$finalItemPrice,
                        'brand' => '-',
                        'type' => 'Refund DP',
                        'imei' => '-',
                        'storage' => null,
                        'condition' => '-',
                        'distributor' => '-',
                        'raw_cost_price' => 0,
                        'source_label' => 'In Store',
                        'source_type' => 'store',
                    ];
                } elseif (empty($details)) {
                    $noteParts = explode("\n", $trx->notes ?? '', 2);
                    $productNameStr = trim($noteParts[0] ?? '');
                    $itemName = $productNameStr ?: ($trx->category ?: 'Item Transaksi');
                    $price = $targetTrxOmset > 0 ? $targetTrxOmset : (float) ($trx->selling_price ?: $trx->paid_amount ?: 0);
                    $details[] = [
                        'id' => 'trx_' . $trx->id,
                        'name' => $itemName,
                        'qty' => 1,
                        'price' => $price,
                        'brand' => '-',
                        'type' => strtoupper($trx->category ?: 'Item'),
                        'imei' => '-',
                        'storage' => null,
                        'condition' => '-',
                        'distributor' => '-',
                        'raw_cost_price' => 0,
                        'source_label' => 'In Store',
                        'source_type' => 'store',
                    ];
                }

                // Filter source if requested
                if ($request->source && $request->source !== 'all') {
                    $allowedSources = is_array($request->source) ? $request->source : explode(',', $request->source);
                    $allowedSources = array_filter(array_map('trim', $allowedSources));
                    if (!empty($allowedSources)) {
                        $details = array_filter($details, fn($d) => in_array($d['source_type'] ?? '', $allowedSources));
                        if (empty($details)) continue;
                    }
                }

                // Filter tab if requested (HP / Non-HP)
                if ($request->tab && $request->tab !== 'all') {
                    if ($request->tab === 'hp') {
                        $details = array_filter($details, fn($d) => ($d['type'] ?? '') !== 'Non-HP');
                    } elseif ($request->tab === 'non_hp') {
                        $details = array_filter($details, fn($d) => ($d['type'] ?? '') === 'Non-HP');
                    }
                    if (empty($details)) continue;
                }

                $itemsModalData = $savedProfit ? ($savedProfit->items_modal ?? []) : [];
                if (!is_array($itemsModalData)) {
                    $itemsModalData = is_string($itemsModalData) ? (json_decode($itemsModalData, true) ?: []) : [];
                }
                $savedNotes = $savedProfit ? ($savedProfit->notes ?? ($itemsModalData['__notes'] ?? '-')) : '-';
                $auditedAtStr = $savedProfit?->updated_at instanceof \DateTimeInterface 
                    ? $savedProfit->updated_at->toDateTimeString() 
                    : (is_string($savedProfit?->updated_at) ? $savedProfit->updated_at : ($trx->audited_at ?? '-'));

                $trxDateStr = $trx->reporting_date 
                    ? (is_string($trx->reporting_date) ? substr($trx->reporting_date, 0, 10) : ($trx->reporting_date instanceof \DateTimeInterface ? $trx->reporting_date->format('Y-m-d') : date('Y-m-d')))
                    : ($trx->created_at ? (is_string($trx->created_at) ? substr($trx->created_at, 0, 10) : ($trx->created_at instanceof \DateTimeInterface ? $trx->created_at->format('Y-m-d') : date('Y-m-d'))) : date('Y-m-d'));

                foreach ($details as $detail) {
                    $itemJual = $detail['price'] * $detail['qty'];
                    $isItemNonHp = ($detail['type'] ?? '') === 'Non-HP';
                    $adminCost = $isItemNonHp 
                        ? $findAdminCost('', $detail['name'], '', '')
                        : $findAdminCost($detail['brand'] ?? '', $detail['name'] ?? '', $detail['storage'] ?? '', $detail['condition'] ?? 'second');

                    $rawCost = (float)($detail['raw_cost_price'] ?? 0);
                    if ($rawCost > 0) {
                        $defaultItemModal = $rawCost;
                    } elseif ($adminCost > 0) {
                        $defaultItemModal = $adminCost;
                    } else {
                        if ($itemJual > 0) {
                            if ($isItemNonHp) {
                                $defaultItemModal = round($itemJual * 0.90);
                            } else {
                                $cond = strtolower(trim((string) ($detail['condition'] ?? 'second')));
                                $isNew = ($cond === 'new' || str_contains($cond, 'baru'));
                                $defaultItemModal = $isNew ? round($itemJual * 0.97) : round($itemJual * 0.94);
                            }
                        } else {
                            $defaultItemModal = 0;
                        }
                    }

                    $savedItemModal = isset($itemsModalData[$detail['id']]) ? (float) $itemsModalData[$detail['id']] : null;
                    if ($isAudited) {
                        $effectiveModalAudit = $savedItemModal !== null ? $savedItemModal : $defaultItemModal;
                        $profitAudit = $itemJual - $effectiveModalAudit;
                    } else {
                        $effectiveModalAudit = 0;
                        $profitAudit = 0;
                    }
                    $profitSystem = $itemJual - $defaultItemModal;

                    $totalQty += $detail['qty'];
                    $totalJual += $itemJual;
                    $totalModalSistem += $defaultItemModal;
                    $totalModalAudit += $effectiveModalAudit;
                    $totalProfitSistem += $profitSystem;
                    $totalProfitAudit += $profitAudit;

                    $customerPhone = $trx->customer_phone ?: $trx->customer_wa ?: $trx->shopee_phone ?: '-';

                    $excelRows[] = [
                        $rowNo++,
                        $trxDateStr,
                        $trx->receipt_id,
                        $outletName,
                        $trx->inventoryUser?->name ?? $trx->user?->name ?? '-',
                        $trx->customer_name ?? $trx->receiver_name ?? '-',
                        (!empty($customerPhone) && $customerPhone !== '-') ? "\t" . $customerPhone : '-',
                        $trx->category,
                        $detail['type'],
                        $detail['brand'],
                        $detail['name'],
                        (!empty($detail['imei']) && $detail['imei'] !== '-') ? "\t" . $detail['imei'] : '-',
                        $detail['condition'] === 'new' ? 'Baru' : ($detail['condition'] === 'ex_ibox' ? 'Ex iBox' : 'Second'),
                        $detail['source_label'],
                        $detail['distributor'],
                        $detail['qty'],
                        (float) $itemJual,
                        (float) $defaultItemModal,
                        (float) $effectiveModalAudit,
                        (float) $profitSystem,
                        (float) $profitAudit,
                        $isAudited ? 'Sudah Diaudit' : 'Belum Diaudit',
                        $auditorName,
                        $auditedAtStr,
                        $savedNotes,
                        $trx->notes ?: '-',
                        (float) $prevDpAmount
                    ];
                }
            }

            // Total row
            $excelRows[] = [
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                'TOTAL',
                '',
                '',
                '',
                '',
                $totalQty,
                (float) $totalJual,
                (float) $totalModalSistem,
                (float) $totalModalAudit,
                (float) $totalProfitSistem,
                (float) $totalProfitAudit,
                '',
                '',
                '',
                '',
                '',
                ''
            ];

            $xlsx = \App\Utils\SimpleXLSXGen::fromArray($excelRows, 'Audit Profit');
            $filename = "LAPORAN_AUDIT_PROFIT_{$startDate}_SD_{$endDate}.xlsx";

            return response((string) $xlsx, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
                'Cache-Control' => 'max-age=0',
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Export Profit Excel Error: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);
            $origin = $request->header('Origin', '*');
            return response()->json(['message' => 'Export failed: ' . $e->getMessage()], 500, [
                'Access-Control-Allow-Origin' => $origin,
                'Access-Control-Allow-Credentials' => 'true',
            ]);
        }
    }

    /**
     * Get stock-in data for audit.
     */
    public function stockIn(Request $request)
    {
        $user = $request->user();
        $branchIds = $user->getAccessibleBranchIds();
        $onlineShopIds = $user->getAccessibleOnlineShopIds();
        $warehouseIds = $user->getAccessibleWarehouseIds();
        $distributorIds = $user->getAccessibleDistributorIds();

        $logicalNow = now()->hour < 5 ? now()->subDay() : now();
        if ($request->query('period') === 'all' || $request->query('start_date') === 'all' || ($request->has('start_date') && empty($request->start_date) && $request->has('end_date') && empty($request->end_date))) {
            $startDate = '2000-01-01';
            $endDate = now()->toDateString();
        } else {
            $startDate = $request->start_date ?? $logicalNow->copy()->startOfMonth()->toDateString();
            $endDate = $request->end_date ?? $logicalNow->copy()->endOfMonth()->toDateString();
        }

        // Role-based Date Restriction
        if (!$user->hasRole(['audit', 'super_admin', 'admin_produk', 'leader', 'owner', 'analist'])) {
            $today = $logicalNow->toDateString();
            $yesterday = $logicalNow->copy()->subDay()->toDateString();
            $startOfThisMonth = $logicalNow->copy()->startOfMonth()->toDateString();
            $startOfLastMonth = $logicalNow->copy()->subMonth()->startOfMonth()->toDateString();

            if ($startDate === $endDate) {
                if ($startDate < $yesterday) {
                    $startDate = $today;
                    $endDate = $today;
                }
            } else {
                if ($startDate < $startOfLastMonth) {
                    $startDate = $startOfThisMonth;
                    if ($endDate < $startOfThisMonth) {
                        $endDate = $logicalNow->copy()->endOfMonth()->toDateString();
                    }
                }
                if (date('Y', strtotime($startDate)) < $logicalNow->format('Y')) {
                    $startDate = $startOfThisMonth;
                }
            }
        }

        $requestedBranchId = $request->branch_id;
        $requestedOnlineShopId = $request->online_shop_id;
        $requestedWarehouseId = $request->warehouse_id;
        $requestedDistributorId = $request->distributor_id;

        $categories = ['barang_masuk', 'pindah_cabang_masuk', 'pindah_cabang'];

        $query = StockOut::with(['items.product', 'nonHpItems.product', 'user', 'inventoryUser', 'auditAnswers.auditor', 'destination'])
            ->whereIn('category', $categories)
            ->whereBetween('reporting_date', [$startDate, $endDate])
            ->when($request->category && $request->category !== 'all', function ($q) use ($request) {
                $q->where('category', $request->category);
            });

        // Only received transfers are relevant for "In"
        $query->where(function ($q) {
            $q->where('category', '!=', 'pindah_cabang')
                ->orWhere('status', 'received');
        });

        // Filter by location
        $query->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
            // For barang_masuk_inventory (manual), filter by StockOut location or fallback to inventoryUser
            $q->where(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                $sub->whereIn('category', ['barang_masuk', 'Barang Masuk Inventory']);
                $sub->where(function ($locQ) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                    if ($requestedBranchId) {
                        $locQ->where('branch_id', $requestedBranchId)
                            ->orWhere(function ($q2) use ($requestedBranchId) {
                                $q2->whereNull('branch_id')->whereNull('warehouse_id')->whereNull('online_shop_id')
                                    ->whereHas('inventoryUser', fn($sq) => $sq->where('branch_id', $requestedBranchId));
                            });
                    } elseif ($requestedOnlineShopId) {
                        $locQ->where('online_shop_id', $requestedOnlineShopId)
                            ->orWhere(function ($q2) use ($requestedOnlineShopId) {
                                $q2->whereNull('branch_id')->whereNull('warehouse_id')->whereNull('online_shop_id')
                                    ->whereHas('inventoryUser', fn($sq) => $sq->where('online_shop_id', $requestedOnlineShopId));
                            });
                    } elseif ($requestedWarehouseId) {
                        $locQ->where('warehouse_id', $requestedWarehouseId)
                            ->orWhere(function ($q2) use ($requestedWarehouseId) {
                                $q2->whereNull('branch_id')->whereNull('warehouse_id')->whereNull('online_shop_id')
                                    ->whereHas('inventoryUser', fn($sq) => $sq->where('warehouse_id', $requestedWarehouseId));
                            });
                    } elseif ($requestedDistributorId) {
                        $locQ->where('distributor_id', $requestedDistributorId)
                            ->orWhere(function ($q2) use ($requestedDistributorId) {
                                $q2->whereNull('branch_id')->whereNull('warehouse_id')->whereNull('online_shop_id')
                                    ->whereHas('inventoryUser', fn($sq) => $sq->where('distributor_id', $requestedDistributorId));
                            });
                    } else {
                        if (!empty($branchIds)) {
                            $locQ->orWhereIn('branch_id', $branchIds)
                                ->orWhere(function ($q2) use ($branchIds) {
                                    $q2->whereNull('branch_id')->whereNull('warehouse_id')->whereNull('online_shop_id')
                                        ->whereHas('inventoryUser', fn($sq) => $sq->whereIn('branch_id', $branchIds));
                                });
                        }
                        if (!empty($onlineShopIds)) {
                            $locQ->orWhereIn('online_shop_id', $onlineShopIds)
                                ->orWhere(function ($q2) use ($onlineShopIds) {
                                    $q2->whereNull('branch_id')->whereNull('warehouse_id')->whereNull('online_shop_id')
                                        ->whereHas('inventoryUser', fn($sq) => $sq->whereIn('online_shop_id', $onlineShopIds));
                                });
                        }
                        if (!empty($warehouseIds)) {
                            $locQ->orWhereIn('warehouse_id', $warehouseIds)
                                ->orWhere(function ($q2) use ($warehouseIds) {
                                    $q2->whereNull('branch_id')->whereNull('warehouse_id')->whereNull('online_shop_id')
                                        ->whereHas('inventoryUser', fn($sq) => $sq->whereIn('warehouse_id', $warehouseIds));
                                });
                        }
                        if (!empty($distributorIds)) {
                            $locQ->orWhereIn('distributor_id', $distributorIds)
                                ->orWhere(function ($q2) use ($distributorIds) {
                                    $q2->whereNull('branch_id')->whereNull('warehouse_id')->whereNull('online_shop_id')
                                        ->whereHas('inventoryUser', fn($sq) => $sq->whereIn('distributor_id', $distributorIds));
                                });
                        }
                    }
                });
            });

            // For pindah_cabang (transfers), filter by destination
            $q->orWhere(function ($sub) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
                $sub->where('category', 'pindah_cabang');
                if ($requestedBranchId) {
                    $sub->where('destination_type', 'branch')->where('destination_id', $requestedBranchId);
                } elseif ($requestedOnlineShopId) {
                    $sub->where('destination_type', 'online_shop')->where('destination_id', $requestedOnlineShopId);
                } elseif ($requestedWarehouseId) {
                    $sub->where('destination_type', 'warehouse')->where('destination_id', $requestedWarehouseId);
                } elseif ($requestedDistributorId) {
                    $sub->where('destination_type', 'distributor')->where('destination_id', $requestedDistributorId);
                } else {
                    $sub->where(function ($inner) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                        if (!empty($branchIds)) {
                            $inner->orWhere(function ($ss) use ($branchIds) {
                                $ss->where('destination_type', 'branch')->whereIn('destination_id', $branchIds);
                            });
                        }
                        if (!empty($onlineShopIds)) {
                            $inner->orWhere(function ($ss) use ($onlineShopIds) {
                                $ss->where('destination_type', 'online_shop')->whereIn('destination_id', $onlineShopIds);
                            });
                        }
                        if (!empty($warehouseIds)) {
                            $inner->orWhere(function ($ss) use ($warehouseIds) {
                                $ss->where('destination_type', 'warehouse')->whereIn('destination_id', $warehouseIds);
                            });
                        }
                        if (!empty($distributorIds)) {
                            $inner->orWhere(function ($ss) use ($distributorIds) {
                                $ss->where('destination_type', 'distributor')->whereIn('destination_id', $distributorIds);
                            });
                        }
                    });
                }
            });
        });

        $totalSudahDiaudit = (clone $query)->whereHas('auditAnswers')->count();
        $totalBelumDiaudit = (clone $query)->whereDoesntHave('auditAnswers')->count();
        $totalTransactions = (clone $query)->count();

        $paginatedIn = $query->latest()->paginate(50);

        $records = collect($paginatedIn->items())->map(function ($trx) {
            $hpItemsCount = $trx->items->count();
            // Non-HP count from audit payload or relation
            $nonHpItemsCount = 0;
            if ($trx->items->isEmpty()) {
                if (is_array($trx->non_hp_items)) {
                    $nonHpItemsCount = collect($trx->non_hp_items)->sum('quantity');
                } elseif ($trx->nonHpItems->isNotEmpty()) {
                    $nonHpItemsCount = $trx->nonHpItems->sum('quantity');
                }
            }

            // Audit score
            $auditAnsCount = $trx->auditAnswers->count();
            $yesCount = $trx->auditAnswers->where('answer', true)->count();
            $currentQuestions = Question::where('category', $trx->category)->count();

            // Only calculate score if there is at least 1 answer
            $score = null;
            if ($auditAnsCount > 0 && $currentQuestions > 0) {
                $score = round(($yesCount / $currentQuestions) * 100);
            }

            $sourceLabel = 'Unknown';
            if ($trx->category === 'pindah_cabang') {
                $sourceUser = $trx->user;
                $sourceLabel = $sourceUser->branch?->name ?? $sourceUser->warehouse?->name ?? 'External';
            } else {
                $sourceLabel = 'Manual Entry';
            }

            $outletName = 'APEX POS';
            if ($trx->branch_id) {
                $branch = \App\Models\Branch::find($trx->branch_id);
                if ($branch)
                    $outletName = $branch->name;
            } elseif ($trx->online_shop_id) {
                $shop = \App\Models\OnlineShop::find($trx->online_shop_id);
                if ($shop)
                    $outletName = $shop->name;
            } elseif ($trx->warehouse_id) {
                $warehouse = \App\Models\Warehouse::find($trx->warehouse_id);
                if ($warehouse)
                    $outletName = $warehouse->name;
            } else {
                $invUser = $trx->inventoryUser ?? $trx->user;
                if ($invUser) {
                    if ($invUser->branch_id) {
                        $branch = \App\Models\Branch::find($invUser->branch_id);
                        if ($branch)
                            $outletName = $branch->name;
                    } elseif ($invUser->online_shop_id) {
                        $shop = \App\Models\OnlineShop::find($invUser->online_shop_id);
                        if ($shop)
                            $outletName = $shop->name;
                    } elseif ($invUser->warehouse_id) {
                        $warehouse = \App\Models\Warehouse::find($invUser->warehouse_id);
                        if ($warehouse)
                            $outletName = $warehouse->name;
                    }
                }
            }

            $actualCategory = $trx->category;
            // Map for frontend display in the context of Stock In audit
            $displayCategory = $actualCategory;
            if ($actualCategory === 'pindah_cabang') {
                $displayCategory = 'pindah_cabang_masuk';
            } elseif ($actualCategory === 'Barang Masuk Inventory') {
                $displayCategory = 'barang_masuk';
            }

            return [
                'id' => $trx->id,
                'date' => $trx->created_at->toDateTimeString(),
                'updated_at' => ($trx->category === 'cancel_penjualan' && $trx->cancelled_at) ? $trx->cancelled_at->toDateTimeString() : $trx->updated_at?->toDateTimeString(),
                'receipt_id' => $trx->receipt_id,
                'category' => $displayCategory,
                'type' => $trx->items->isNotEmpty() ? 'HP' : 'Non-HP',
                'brand_names' => collect()->concat($trx->items->map(fn($i) => $i->product->brand ?? '-'))->concat($trx->nonHpItems->map(fn($i) => $i->product->brand ?? '-'))->unique()->filter(fn($b) => $b !== '-')->implode(', ') ?: '-',
                'product_names' => collect()->concat($trx->items->map(fn($i) => $i->product->name ?? '-'))->concat($trx->nonHpItems->map(fn($i) => $i->product->name ?? '-'))->unique()->filter(fn($n) => $n !== '-')->implode(', ') ?: '-',
                'imeis' => $trx->items->map(fn($i) => $i->imei)->filter()->implode(', ') ?: '-',
                'storages' => $trx->items->map(fn($i) => $i->ram && $i->storage ? $i->ram . '/' . $i->storage : $i->storage)->filter()->unique()->implode(', ') ?: null,
                'conditions' => $trx->items->map(fn($i) => match ($i->condition) {
                    'new' => 'Baru',
                    'ex_ibox' => 'Ex iBox',
                    default => 'Second'
                })->filter()->unique()->implode(', ') ?: null,
                'qty' => $hpItemsCount + $nonHpItemsCount,
                'source' => $sourceLabel,
                'outlet_name' => $outletName,
                'audit_score' => $score,
                'latest_auditor_name' => $trx->latest_auditor_name,
                'audited_at' => $trx->audited_at,
                'audit_answered' => $auditAnsCount,
                'audit_total' => $currentQuestions,
            ];
        });

        return response()->json([
            'audit_stats' => [
                'sudah_diaudit' => $totalSudahDiaudit,
                'belum_diaudit' => $totalBelumDiaudit,
                'total_transaksi' => $totalTransactions
            ],
            'data' => $records,
            'current_page' => $paginatedIn->currentPage(),
            'last_page' => $paginatedIn->lastPage(),
            'total' => $paginatedIn->total(),
            'per_page' => $paginatedIn->perPage(),
        ]);
    }

    /**
     * Get stock-out data for audit.
     */
    public function stockOut(Request $request)
    {
        $user = $request->user();
        $branchIds = $user->getAccessibleBranchIds();
        $onlineShopIds = $user->getAccessibleOnlineShopIds();
        $warehouseIds = $user->getAccessibleWarehouseIds();
        $distributorIds = $user->getAccessibleDistributorIds();

        $logicalNow = now()->hour < 5 ? now()->subDay() : now();
        if ($request->query('period') === 'all' || $request->query('start_date') === 'all' || ($request->has('start_date') && empty($request->start_date) && $request->has('end_date') && empty($request->end_date))) {
            $startDate = '2000-01-01';
            $endDate = now()->toDateString();
        } else {
            $startDate = $request->start_date ?? $logicalNow->copy()->startOfMonth()->toDateString();
            $endDate = $request->end_date ?? $logicalNow->copy()->endOfMonth()->toDateString();
        }

        // Role-based Date Restriction
        if (!$user->hasRole(['audit', 'super_admin', 'admin_produk', 'leader', 'owner', 'analist'])) {
            $today = $logicalNow->toDateString();
            $yesterday = $logicalNow->copy()->subDay()->toDateString();
            $startOfThisMonth = $logicalNow->copy()->startOfMonth()->toDateString();
            $startOfLastMonth = $logicalNow->copy()->subMonth()->startOfMonth()->toDateString();

            if ($startDate === $endDate) {
                if ($startDate < $yesterday) {
                    $startDate = $today;
                    $endDate = $today;
                }
            } else {
                if ($startDate < $startOfLastMonth) {
                    $startDate = $startOfThisMonth;
                    if ($endDate < $startOfThisMonth) {
                        $endDate = $logicalNow->copy()->endOfMonth()->toDateString();
                    }
                }
                if (date('Y', strtotime($startDate)) < $logicalNow->format('Y')) {
                    $startDate = $startOfThisMonth;
                }
            }
        }

        $requestedBranchId = $request->branch_id;
        $requestedOnlineShopId = $request->online_shop_id;
        $requestedWarehouseId = $request->warehouse_id;
        $requestedDistributorId = $request->distributor_id;

        $categories = [
            'pindah_cabang',
            'retur',
            'kesalahan_input',
            'giveaway_customer',
            'bundling',
            'hadiah',
            'brand_ambassador',
            'promo',
            'inventaris',
            'event_sponsorship',
            'hilang',
            'keluar',
            'rusak',
            'mati',
            'retur_distributor',
        ];

        $query = StockOut::with(['items.product.brandRelation', 'nonHpItems.product.brandRelation', 'user', 'inventoryUser', 'auditAnswers.auditor', 'destination', 'cancelledByUser'])
            ->whereIn('category', $categories)
            ->whereBetween('reporting_date', [$startDate, $endDate])
            ->when($request->category && $request->category !== 'all', function ($q) use ($request) {
                $q->where('category', $request->category);
            });

        // Filter by location
        $query->where(function ($q) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds, $requestedBranchId, $requestedOnlineShopId, $requestedWarehouseId, $requestedDistributorId) {
            if ($requestedBranchId) {
                $q->where('stock_outs.branch_id', $requestedBranchId)
                    ->orWhere(function ($fallbackQ) use ($requestedBranchId) {
                        $fallbackQ->whereNull('stock_outs.branch_id')
                            ->whereNull('stock_outs.warehouse_id')
                            ->whereNull('stock_outs.online_shop_id')
                            ->where(function ($uq) use ($requestedBranchId) {
                                $uq->whereHas('inventoryUser', fn($sq) => $sq->where('branch_id', $requestedBranchId))
                                   ->orWhereHas('user', fn($sq) => $sq->where('branch_id', $requestedBranchId));
                            });
                    });
            } elseif ($requestedOnlineShopId) {
                $q->where('stock_outs.online_shop_id', $requestedOnlineShopId)
                    ->orWhere(function ($fallbackQ) use ($requestedOnlineShopId) {
                        $fallbackQ->whereNull('stock_outs.branch_id')
                            ->whereNull('stock_outs.warehouse_id')
                            ->whereNull('stock_outs.online_shop_id')
                            ->where(function ($uq) use ($requestedOnlineShopId) {
                                $uq->whereHas('inventoryUser', fn($sq) => $sq->where('online_shop_id', $requestedOnlineShopId))
                                   ->orWhereHas('user', fn($sq) => $sq->where('online_shop_id', $requestedOnlineShopId));
                            });
                    });
            } elseif ($requestedWarehouseId) {
                $q->where('stock_outs.warehouse_id', $requestedWarehouseId)
                    ->orWhere(function ($fallbackQ) use ($requestedWarehouseId) {
                        $fallbackQ->whereNull('stock_outs.branch_id')
                            ->whereNull('stock_outs.warehouse_id')
                            ->whereNull('stock_outs.online_shop_id')
                            ->where(function ($uq) use ($requestedWarehouseId) {
                                $uq->whereHas('inventoryUser', fn($sq) => $sq->where('warehouse_id', $requestedWarehouseId))
                                   ->orWhereHas('user', fn($sq) => $sq->where('warehouse_id', $requestedWarehouseId));
                            });
                    });
            } elseif ($requestedDistributorId) {
                $q->where('stock_outs.distributor_id', $requestedDistributorId)
                    ->orWhere(function ($fallbackQ) use ($requestedDistributorId) {
                        $fallbackQ->whereNull('stock_outs.branch_id')
                            ->whereNull('stock_outs.warehouse_id')
                            ->whereNull('stock_outs.online_shop_id')
                            ->where(function ($uq) use ($requestedDistributorId) {
                                $uq->whereHas('inventoryUser', fn($sq) => $sq->where('distributor_id', $requestedDistributorId))
                                   ->orWhereHas('user', fn($sq) => $sq->where('distributor_id', $requestedDistributorId));
                            });
                    });
            } else {
                $hasRestrictions = !empty($branchIds) || !empty($onlineShopIds) || !empty($warehouseIds) || !empty($distributorIds);
                if ($hasRestrictions) {
                    $q->where(function ($sq) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                        if (!empty($branchIds)) $sq->orWhereIn('stock_outs.branch_id', $branchIds);
                        if (!empty($onlineShopIds)) $sq->orWhereIn('stock_outs.online_shop_id', $onlineShopIds);
                        if (!empty($warehouseIds)) $sq->orWhereIn('stock_outs.warehouse_id', $warehouseIds);
                        if (!empty($distributorIds)) $sq->orWhereIn('stock_outs.distributor_id', $distributorIds);
                    })->orWhere(function ($fallbackQ) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                        $fallbackQ->whereNull('stock_outs.branch_id')
                            ->whereNull('stock_outs.warehouse_id')
                            ->whereNull('stock_outs.online_shop_id')
                            ->where(function ($uq) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                                $uq->whereHas('inventoryUser', function ($sq) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                                    if (!empty($branchIds)) $sq->orWhereIn('branch_id', $branchIds);
                                    if (!empty($onlineShopIds)) $sq->orWhereIn('online_shop_id', $onlineShopIds);
                                    if (!empty($warehouseIds)) $sq->orWhereIn('warehouse_id', $warehouseIds);
                                    if (!empty($distributorIds)) $sq->orWhereIn('distributor_id', $distributorIds);
                                })->orWhereHas('user', function ($sq) use ($branchIds, $onlineShopIds, $warehouseIds, $distributorIds) {
                                    if (!empty($branchIds)) $sq->orWhereIn('branch_id', $branchIds);
                                    if (!empty($onlineShopIds)) $sq->orWhereIn('online_shop_id', $onlineShopIds);
                                    if (!empty($warehouseIds)) $sq->orWhereIn('warehouse_id', $warehouseIds);
                                    if (!empty($distributorIds)) $sq->orWhereIn('distributor_id', $distributorIds);
                                });
                            });
                    });
                }
            }
        });

        $totalSudahDiaudit = (clone $query)->whereHas('auditAnswers')->count();
        $totalBelumDiaudit = (clone $query)->whereDoesntHave('auditAnswers')->whereNotIn('category', ['cancel_penjualan', 'kesalahan_input'])->count();
        $totalCancelGlobal = (clone $query)->whereIn('category', ['cancel_penjualan', 'kesalahan_input'])->count();
        $totalTransactions = (clone $query)->count();

        $paginatedOut = $query->latest()->paginate(50);

        // Pre-fetch meta data to avoid N+1 in map loop
        $branches = Branch::all()->keyBy('id');
        $onlineShops = OnlineShop::all()->keyBy('id');
        $warehouses = Warehouse::all()->keyBy('id');
        $questions = Question::all()->groupBy('category');

        $records = collect($paginatedOut->items())->map(function ($trx) use ($branches, $onlineShops, $warehouses, $questions) {
            $hpItemsCount = $trx->items->count();
            $nonHpItemsCount = 0;
            if ($trx->items->isEmpty()) {
                if (is_array($trx->non_hp_items))
                    $nonHpItemsCount = collect($trx->non_hp_items)->sum('quantity');
                elseif ($trx->nonHpItems->isNotEmpty())
                    $nonHpItemsCount = $trx->nonHpItems->sum('quantity');
            }

            $answers = $trx->auditAnswers;
            $yesCount = $answers->where('answer', true)->count();
            $currentQuestions = $questions->get($trx->category, collect());
            $totalQuestions = $currentQuestions->count();

            foreach ($currentQuestions as $cq) {
                $existingAns = $answers->firstWhere('question_id', $cq->id);
                if ($existingAns && $existingAns->question_content && $existingAns->question_content !== $cq->content)
                    $totalQuestions++;
            }
            foreach ($answers as $ans) {
                if ($ans->question_id === null || !$currentQuestions->contains('id', $ans->question_id))
                    $totalQuestions++;
            }

            $score = ($answers->isNotEmpty() && $totalQuestions > 0) ? round(($yesCount / $totalQuestions) * 100) : null;

            $sourceLabel = 'Manual Entry';
            if ($trx->category === 'pindah_cabang' && $trx->destination)
                $sourceLabel = $trx->destination->name;
            elseif (in_array($trx->category, ['penjualan_offline', 'orderan_online']))
                $sourceLabel = 'Customer';

            $outletName = 'APEX POS';
            if ($trx->branch_id && isset($branches[$trx->branch_id])) {
                $outletName = $branches[$trx->branch_id]->name;
            } elseif ($trx->online_shop_id && isset($onlineShops[$trx->online_shop_id])) {
                $outletName = $onlineShops[$trx->online_shop_id]->name;
            } elseif ($trx->warehouse_id && isset($warehouses[$trx->warehouse_id])) {
                $outletName = $warehouses[$trx->warehouse_id]->name;
            } else {
                $invUser = $trx->inventoryUser ?? $trx->user;
                if ($invUser) {
                    if ($invUser->branch_id && isset($branches[$invUser->branch_id]))
                        $outletName = $branches[$invUser->branch_id]->name;
                    elseif ($invUser->online_shop_id && isset($onlineShops[$invUser->online_shop_id]))
                        $outletName = $onlineShops[$invUser->online_shop_id]->name;
                    elseif ($invUser->warehouse_id && isset($warehouses[$invUser->warehouse_id]))
                        $outletName = $warehouses[$invUser->warehouse_id]->name;
                }
            }

            $inputUser = $trx->user;
            $inputOutletName = '-';
            if ($inputUser) {
                if ($inputUser->branch_id && isset($branches[$inputUser->branch_id]))
                    $inputOutletName = $branches[$inputUser->branch_id]->name;
                elseif ($inputUser->online_shop_id && isset($onlineShops[$inputUser->online_shop_id]))
                    $inputOutletName = $onlineShops[$inputUser->online_shop_id]->name;
                elseif ($inputUser->warehouse_id && isset($warehouses[$inputUser->warehouse_id]))
                    $inputOutletName = $warehouses[$inputUser->warehouse_id]->name;
            }

            return [
                'id' => $trx->id,
                'date' => $trx->created_at->toDateTimeString(),
                'updated_at' => (in_array($trx->category, ['cancel_penjualan', 'kesalahan_input']) && $trx->cancelled_at) ? $trx->cancelled_at->toDateTimeString() : $trx->updated_at?->toDateTimeString(),
                'receipt_id' => $trx->receipt_id,
                'category' => $trx->category,
                'type' => $hpItemsCount > 0 ? 'HP' : 'Non-HP',
                'brand_names' => collect()->concat($trx->items->map(fn($i) => $i->product->brand ?? $i->product->brandRelation->name ?? '-'))->concat($trx->nonHpItems->map(fn($i) => $i->product->brand ?? $i->product->brandRelation->name ?? '-'))->unique()->filter(fn($b) => $b !== '-')->implode(', ') ?: '-',
                'product_names' => collect()->concat($trx->items->map(fn($i) => $i->product->name ?? '-'))->concat($trx->nonHpItems->map(fn($i) => $i->product->name ?? '-'))->unique()->filter(fn($n) => $n !== '-')->implode(', ') ?: '-',
                'imeis' => $trx->items->map(fn($i) => $i->imei)->filter()->implode(', ') ?: '-',
                'storages' => $trx->items->map(fn($i) => $i->ram && $i->storage ? $i->ram . '/' . $i->storage : $i->storage)->filter()->unique()->implode(', ') ?: null,
                'conditions' => $trx->items->map(fn($i) => match ($i->condition) {
                    'new' => 'Baru',
                    'ex_ibox' => 'Ex iBox',
                    default => 'Second'
                })->filter()->unique()->implode(', ') ?: null,
                'qty' => $hpItemsCount + $nonHpItemsCount,
                'source' => $sourceLabel,
                'outlet_name' => $outletName,
                'input_location' => $inputOutletName,
                'audit_score' => $score,
                'latest_auditor_name' => $trx->latest_auditor_name,
                'audited_at' => $trx->audited_at,
                'audit_total' => $totalQuestions,
                'cancelled_by_name' => $trx->category === 'kesalahan_input' ? ($trx->user?->name ?? '') : ($trx->cancelledByUser?->name ?? ''),
                'deletion_category' => $trx->deletion_category,
                'correct_data' => $trx->correct_data,
                'cancel_reason' => $trx->category === 'kesalahan_input' ? $trx->deletion_reason : $trx->cancel_reason,
                'detailed_items' => collect()->concat(
                    $trx->items->map(fn($i) => [
                        'type' => 'HP',
                        'brand' => $i->product->brand ?? $i->product->brandRelation->name ?? '-',
                        'name' => $i->product->name ?? '-',
                        'imei' => $i->imei ?? '-',
                        'storage' => $i->ram && $i->storage ? $i->ram . '/' . $i->storage : $i->storage,
                        'color' => $i->color ?? null,
                        'condition' => match ($i->condition) {
                            'new' => 'Baru',
                            'ex_ibox' => 'Ex iBox',
                            default => 'Second'
                        },
                        'qty' => 1
                    ])
                )->concat(
                        $trx->nonHpItems->map(fn($i) => [
                            'type' => 'Non-HP',
                            'brand' => $i->product->brand ?? $i->product->brandRelation->name ?? '-',
                            'name' => $i->product->name ?? '-',
                            'imei' => '-',
                            'storage' => '-',
                            'condition' => '-',
                            'qty' => $i->quantity ?? 1
                        ])
                    )->values()->toArray(),
            ];
        });

        return response()->json([
            'audit_stats' => [
                'sudah_diaudit' => $totalSudahDiaudit,
                'belum_diaudit' => $totalBelumDiaudit,
                'total_cancel' => $totalCancelGlobal,
                'total_transaksi' => $totalTransactions
            ],
            'data' => $records,
            'current_page' => $paginatedOut->currentPage(),
            'last_page' => $paginatedOut->lastPage(),
            'total' => $paginatedOut->total(),
            'per_page' => $paginatedOut->perPage(),
        ]);
    }

    /**
     * Get checklist for stock-in audit.
     */
    public function getStockInChecklist($stockOutId)
    {
        return $this->getChecklist($stockOutId);
    }

    /**
     * Save checklist for stock-in audit.
     */
    public function saveStockInChecklist(Request $request, $stockOutId)
    {
        return $this->saveChecklist($request, $stockOutId);
    }

    /**
     * Get checklist for stock-out audit.
     */
    public function getStockOutChecklist($stockOutId)
    {
        return $this->getChecklist($stockOutId);
    }

    /**
     * Save checklist for stock-out audit.
     */
    public function saveStockOutChecklist(Request $request, $stockOutId)
    {
        return $this->saveChecklist($request, $stockOutId);
    }

    public function audit(Request $request)
    {
        $salesResponse = $this->sales($request);
        $data = $salesResponse->getData(true)['report_summary'] ?? null;

        if (!$data || isset($data['error'])) {
            return response()->json(['report' => "Terjadi kesalahan saat memproses data: " . ($data['error'] ?? 'Data tidak ditemukan')]);
        }

        $branchName = 'CABANG TRIAL [UPDATED]';
        if ($request->branch_id) {
            $branch = \App\Models\Branch::find($request->branch_id);
            if ($branch)
                $branchName = $branch->name . ' [UPDATED]';
        }

        if ($request->query('period') === 'all' || $request->start_date === 'all' || $request->start_date === '2000-01-01') {
            $date = 'SEMUA TANGGAL';
        } else {
            $date = $request->start_date ? date('d F Y', strtotime($request->start_date)) : date('d F Y');
        }
        $payments = $data['payments'] ?? [];
        $pTotal = $data['payment_total'] ?? 0;
        $dMap = $data['dist_map'] ?? [];
        $dMapRp = $data['dist_map_rp'] ?? [];
        $sReport = $data['stock_report'] ?? [];
        $sDetails = $data['stock_details'] ?? [];

        $report = "*LAPORAN PENJUALAN *\n" . strtoupper($branchName) . "\n$date\n============\n\nPENJUALAN ALL\n\n";

        if (empty($payments) || $pTotal == 0) {
            $report .= "Belum ada transaksi\n\n";
        } else {
            foreach ($payments as $method => $amt) {
                if ($amt != 0) {
                    $report .= strtoupper($method) . " : Rp " . number_format($amt, 0, ',', '.') . "\n";
                }
            }
        }

        $report .= "\n*Total : Rp " . number_format($pTotal, 0, ',', '.') . "*\n";
        $report .= "__________________\n__________________\n\nRincian Penjualan berdasarkan distributor\n\n";

        $dispMap = [
            'hp' => ['label' => 'Penjualan HP', 'icon' => '🟦'],
            'apple_lux' => ['label' => 'Penjualan Apple Luxury', 'icon' => '🟦'],
            'apply' => ['label' => 'Penjualan apply', 'icon' => '⬜️'],
            'arcis' => ['label' => 'Penjualan arcis', 'icon' => '⬜️'],
            'perdana' => ['label' => 'Penjualan perdana', 'icon' => '⬜️'],
            'jaringan' => ['label' => '4G / LTE', 'icon' => '⬜️'],
            'laptop' => ['label' => 'Penjualan laptop', 'icon' => '⬜️'],
            'tv' => ['label' => 'Penjualan tv', 'icon' => '⬜️'],
            'jasa' => ['label' => 'Penjualan Jasa', 'icon' => '⬜️'],
            'dokter_pstore' => ['label' => 'Dokter Pstore', 'icon' => '⬜️'],
            'inventaris_toko' => ['label' => 'Inventaris Toko', 'icon' => '⬜️'],
            'pspatu' => ['label' => 'Penjualan pspatu', 'icon' => '⬜️'],
            'psshion' => ['label' => 'Penjualan psshion', 'icon' => '⬜️'],
            'icloud' => ['label' => 'Penjualan iCloud', 'icon' => '⬜️'],
        ];

        foreach ($dispMap as $key => $conf) {
            if (isset($dMapRp[$key]) && $dMapRp[$key] > 0) {
                $report .= $conf['icon'] . " " . $conf['label'] . " : Rp " . number_format($dMapRp[$key], 0, ',', '.') . "\n";
            }
        }

        $report .= "__________________\n__________________\nunit HP keluar\n\n";
        $report .= "Iphone           : " . ($dMap['iphone'] ?? 0) . "\n";
        $report .= "Apple Luxury     : " . ($dMap['apple_lux'] ?? 0) . "\n";
        $report .= "Android          : " . ($dMap['android'] ?? 0) . "\n";
        $report .= "Total HP         : " . (($dMap['iphone'] ?? 0) + ($dMap['android'] ?? 0) + ($dMap['apple_lux'] ?? 0)) . "\n\n";

        $acts = $data['activities'] ?? [];
        $report .= "Tukar unit       : " . ($acts['tukar_unit'] ?? 0) . "\n";
        $report .= "Tukar tambah     : " . ($acts['tukar_tambah'] ?? 0) . "\n";
        $report .= "Downgrade        : " . ($acts['downgrade'] ?? 0) . "\n";
        $report .= "Refund           : " . ($acts['refund'] ?? 0) . "\n";
        $report .= "Angkat barang    : " . ($acts['angkat_barang'] ?? 0) . "\n";

        $report .= "\nLaptop           : " . ($dMap['laptop'] ?? 0) . "\nTv               : " . ($dMap['tv'] ?? 0) . "\npengunjung       : .........\n";
        $report .= "__________________\n__________________\n\n*Laporan keuangan*\n\n🔶 total cash ready\n………………\n………………\n\n🔶 RICIAN PENGELUARAN\n………………\n………………\nTotal     :\n\n🔶 RINCIAN DEPOSIT TOKO\n………………\n………………\nTotal     :\n\nAWAL   :\nIN          :\nSISA     :\n__________________\n__________________\n\nRincian Unit & Stok\n\n";

        $stkMap = [
            'apple_lux' => 'stok Apple Luxury',
            'accessories' => 'stok accessories',
            'apply' => 'stok apply',
            'debs' => 'stok debs',
            'arcis' => 'stok arcis',
            'laptop' => 'stok laptop',
            'tv' => 'stok tv',
            'perdana' => 'stok Sim Card',
            'jaringan' => 'stok 4G / LTE',
            'inventaris_toko' => 'stok inventaris toko',
            'pspatu' => 'stok pspatu',
            'psshion' => 'stok psshion',
            'icloud' => 'stok iCloud'
        ];

        foreach ($stkMap as $key => $label) {
            $report .= "🔷 $label\n";
            $items = $sDetails[$key] ?? [];
            if (empty($items)) {
                $report .= "- (kosong)\n\n";
            } else {
                foreach ($items as $name => $qty) {
                    $report .= "- $name : $qty unit\n";
                }
                $report .= "\n";
            }
        }

        $details = $acts['details'] ?? [];
        if (!empty($details['refund']) || !empty($details['angkat_barang'])) {
            $report .= "__________________\n__________________\n\n*Rincian Unit*\n";
            if (!empty($details['refund'])) {
                $report .= "\n*Rincian Refund:*\n";
                foreach ($details['refund'] as $d) {
                    $report .= "• " . ($d['name'] ?? '-') . "\n  IMEI: " . ($d['imei'] ?? '-') . "\n";
                }
            }
            if (!empty($details['angkat_barang'])) {
                $report .= "\n*Rincian Angkat Barang:*\n";
                foreach ($details['angkat_barang'] as $d) {
                    $report .= "• " . ($d['name'] ?? '-') . "\n  IMEI: " . ($d['imei'] ?? '-') . "\n";
                }
            }
        }

        return response()->json(['report' => $report, 'data' => $data]);
    }
}
