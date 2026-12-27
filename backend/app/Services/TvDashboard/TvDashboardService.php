<?php

namespace App\Services\TvDashboard;

use App\Models\TvHourlySummary;
use App\Services\Report\SalesCalculationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class TvDashboardService
{
    public const RANKING_PAGE_SIZE = 20;

    public function __construct(
        private readonly SalesCalculationService $calc
    ) {
    }

    /**
     * Explicit branch IDs excluded from ALL TV dashboard metrics (configured via TV_EXCLUDED_BRANCH_IDS).
     *
     * @return int[]
     */
    public function excludedBranchIds(): array
    {
        return array_values(array_filter(
            array_map('intval', (array) config('kasara.tv_excluded_branch_ids', [69])),
            fn (int $id) => $id > 0
        ));
    }

    /**
     * Idempotent recomputation of tv_hourly_summaries for one business_date (reporting_date)
     * and optionally one branch_id. Deletes existing summary rows and inserts freshly aggregated
     * rows inside a DB transaction so edits, cancels, and retries never double count.
     */
    public function recomputeBusinessDate(string $businessDate, ?int $branchId = null): int
    {
        $now = now();

        $query = DB::table('stock_outs')
            ->leftJoin('users', 'stock_outs.user_id', '=', 'users.id')
            ->whereIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), SalesCalculationService::SALES_CATEGORIES_EXTENDED)
            ->whereNull('stock_outs.deleted_at')
            ->where('stock_outs.reporting_date', $businessDate);

        if ($branchId !== null) {
            $query->whereRaw('COALESCE(stock_outs.branch_id, users.branch_id) = ?', [$branchId]);
        }

        $buckets = [];
        $txCountedUnits = [];

        $query->select(
            'stock_outs.id',
            'stock_outs.category',
            'stock_outs.sub_category',
            'stock_outs.selling_price',
            'stock_outs.paid_amount',
            'stock_outs.dp_amount',
            'stock_outs.total_discount',
            'stock_outs.split_payments',
            'stock_outs.notes',
            'stock_outs.sales_account',
            'stock_outs.receipt_id',
            'stock_outs.reporting_date',
            'stock_outs.created_at',
            DB::raw('COALESCE(stock_outs.branch_id, users.branch_id) as resolved_branch_id'),
            DB::raw('COALESCE(stock_outs.online_shop_id, users.online_shop_id) as resolved_online_shop_id')
        )->orderBy('stock_outs.id')->chunk(2000, function ($rows) use (&$buckets, &$txCountedUnits, $businessDate, $now) {
            $receiptIds = $rows->pluck('receipt_id')->filter()->unique();
            $stockOutIds = $rows->pluck('id')->all();

            $ttData = $receiptIds->isEmpty()
                ? collect()
                : DB::table('tukar_tambahs')
                    ->whereIn('receipt_id', $receiptIds)
                    ->select('receipt_id', 'outgoing_price', 'incoming_cost_price')
                    ->get()
                    ->groupBy('receipt_id');

            $dgData = $receiptIds->isEmpty()
                ? collect()
                : DB::table('downgrades')
                    ->whereIn('receipt_id', $receiptIds)
                    ->select('receipt_id', 'outgoing_price', 'incoming_cost_price')
                    ->get()
                    ->groupBy('receipt_id');

            $hpUnitsByTx = empty($stockOutIds)
                ? collect()
                : DB::table('stock_out_items')
                    ->whereIn('stock_out_id', $stockOutIds)
                    ->select('stock_out_id', DB::raw('COUNT(*) as cnt'))
                    ->groupBy('stock_out_id')
                    ->pluck('cnt', 'stock_out_id');

            foreach ($rows as $tx) {
                $metrics = $this->calc->calculateTransactionMetrics($tx, $ttData, $dgData);
                if ($metrics === null) {
                    continue;
                }

                // If reporting_date differs from created_at's WIB business date (e.g. backdated balancing),
                // place it at 05:00 WIB (start of business day) so it does not skew an unrelated hour.
                $createdBusinessDate = $tx->created_at ? $this->calc->resolveBusinessDate($tx->created_at) : null;
                $hour = ($createdBusinessDate === $businessDate && $tx->created_at)
                    ? $this->calc->resolveHourWib($tx->created_at)
                    : SalesCalculationService::BUSINESS_DAY_CUTOFF_HOUR;

                $isBranch = !empty($tx->resolved_branch_id);
                $locationType = $isBranch ? 'branch' : 'online_shop';
                $locationId = $isBranch ? (int) $tx->resolved_branch_id : (int) ($tx->resolved_online_shop_id ?? 0);

                $key = "{$hour}|{$locationType}|{$locationId}";
                if (!isset($buckets[$key])) {
                    $buckets[$key] = [
                        'business_date' => $businessDate,
                        'hour' => $hour,
                        'location_type' => $locationType,
                        'location_id' => $locationId,
                        'branch_id' => $isBranch ? $locationId : null,
                        'online_shop_id' => $isBranch ? null : ($locationId > 0 ? $locationId : null),
                        'sales_omset' => 0.0,
                        'omset_bersih' => 0.0,
                        'transaction_count' => 0,
                        'unit_count' => 0,
                        'dp_amount' => 0.0,
                        'pelunasan_dp_amount' => 0.0,
                        'refund_amount' => 0.0,
                        'refund_count' => 0,
                        'ab_amount' => 0.0,
                        'ab_count' => 0,
                        'computed_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                $buckets[$key]['sales_omset'] += $metrics['sales_omset'];
                $buckets[$key]['omset_bersih'] += $metrics['omset_bersih'];

                if ($metrics['is_transaction']) {
                    $buckets[$key]['transaction_count']++;
                    if (!isset($txCountedUnits[$tx->id])) {
                        $buckets[$key]['unit_count'] += (int) ($hpUnitsByTx[$tx->id] ?? 0);
                        $txCountedUnits[$tx->id] = true;
                    }
                }
                if ($metrics['is_dp']) {
                    $buckets[$key]['dp_amount'] += $metrics['sales_omset'];
                }
                if ($metrics['is_pelunasan_dp']) {
                    $buckets[$key]['pelunasan_dp_amount'] += $metrics['sales_omset'];
                }
                if ($metrics['is_refund']) {
                    $buckets[$key]['refund_count']++;
                    $buckets[$key]['refund_amount'] += $metrics['refund_amount'];
                }
                if ($metrics['is_ab']) {
                    $buckets[$key]['ab_count']++;
                    $buckets[$key]['ab_amount'] += $metrics['ab_amount'];
                }
            }
        });

        return DB::transaction(function () use ($businessDate, $branchId, $buckets) {
            $deleteQuery = TvHourlySummary::where('business_date', $businessDate);
            if ($branchId !== null) {
                $deleteQuery->where('location_type', 'branch')
                    ->where('location_id', $branchId);
            }
            $deleteQuery->delete();

            if (!empty($buckets)) {
                $chunks = array_chunk(array_values($buckets), 500);
                foreach ($chunks as $chunk) {
                    DB::table('tv_hourly_summaries')->insert($chunk);
                }
            }

            return count($buckets);
        });
    }

    /**
     * Main TV dashboard payload matching the approved sketch layout.
     *
     * @return array<string, mixed>
     */
    public function getDailyDashboard(?string $businessDate = null): array
    {
        $date = $businessDate ?: $this->calc->resolveBusinessDate(now());
        [$startWib, $endWib] = $this->calc->businessDateWindow($date);
        $excludedIds = $this->excludedBranchIds();

        // 1. Hourly aggregation from summary table (excludes TV_EXCLUDED_BRANCH_IDS)
        $hourlyQuery = DB::table('tv_hourly_summaries')
            ->where('business_date', $date);
        $this->applySummaryExclusion($hourlyQuery, $excludedIds);

        $hourlyRows = $hourlyQuery->select(
                'hour',
                DB::raw('SUM(sales_omset) as sales_omset'),
                DB::raw('SUM(omset_bersih) as omset_bersih'),
                DB::raw('SUM(transaction_count) as transaction_count'),
                DB::raw('SUM(unit_count) as unit_count')
            )
            ->groupBy('hour')
            ->get()
            ->keyBy('hour');

        $hourly = [];
        $totalOmset = 0.0;
        $totalOmsetBersih = 0.0;
        $totalTransactions = 0;

        foreach ($this->calc->orderedHours() as $h) {
            $row = $hourlyRows->get($h);
            $omset = $row ? (float) $row->sales_omset : 0.0;
            $bersih = $row ? (float) $row->omset_bersih : 0.0;
            $txCnt = $row ? (int) $row->transaction_count : 0;

            $totalOmset += $omset;
            $totalOmsetBersih += $bersih;
            $totalTransactions += $txCnt;

            $hourly[] = [
                'hour' => str_pad((string) $h, 2, '0', STR_PAD_LEFT),
                'sales_omset' => round($omset, 2),
                'omset_bersih' => round($bersih, 2),
            ];
        }

        // 2. Branch ranking aggregation from summary table
        $branchTotalsQuery = DB::table('tv_hourly_summaries')
            ->where('business_date', $date)
            ->where('location_type', 'branch');
        if (!empty($excludedIds)) {
            $branchTotalsQuery->whereNotIn('location_id', $excludedIds);
        }

        $branchTotals = $branchTotalsQuery->select(
                'location_id',
                DB::raw('SUM(sales_omset) as sales_omset'),
                DB::raw('SUM(omset_bersih) as omset_bersih'),
                DB::raw('SUM(transaction_count) as transaction_count')
            )
            ->groupBy('location_id')
            ->get()
            ->keyBy('location_id');

        $branches = $this->activeProductionBranches($excludedIds);

        $rankedList = $branches->map(function ($b) use ($branchTotals) {
            $agg = $branchTotals->get($b->id);

            return [
                'id' => (int) $b->id,
                'name' => $b->name,
                'sales_omset' => $agg ? round((float) $agg->sales_omset, 2) : 0.0,
                'omset_bersih' => $agg ? round((float) $agg->omset_bersih, 2) : 0.0,
                'transaction_count' => $agg ? (int) $agg->transaction_count : 0,
            ];
        })->sortByDesc('sales_omset')->values()->map(function ($item, $idx) {
            $item['rank'] = $idx + 1;
            return $item;
        })->all();

        $topActive = array_values(array_filter($rankedList, fn ($b) => $b['sales_omset'] > 0));
        $top1 = $topActive[0] ?? null;
        $top2 = $topActive[1] ?? null;
        $top3 = $topActive[2] ?? null;

        // 3. Unit sold per category (donut) — excludes TV_EXCLUDED_BRANCH_IDS
        $catQuery = DB::table('stock_outs')
            ->leftJoin('users', 'stock_outs.user_id', '=', 'users.id')
            ->join('stock_out_items', 'stock_outs.id', '=', 'stock_out_items.stock_out_id')
            ->join('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')
            ->join('products', 'product_details.product_id', '=', 'products.id')
            ->whereIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), SalesCalculationService::SALES_CATEGORIES)
            ->whereNull('stock_outs.deleted_at')
            ->where('products.type', 'hp')
            ->where('stock_outs.reporting_date', $date);
        $this->applyStockOutExclusion($catQuery, $excludedIds);

        $categories = $catQuery->select(
                DB::raw("CASE WHEN (LOWER(products.brand) LIKE '%iphone%' OR LOWER(products.brand) LIKE '%apple%') THEN 'iPhone' ELSE 'Android' END as brand_group"),
                DB::raw("COALESCE(NULLIF(LOWER(product_details.condition), ''), 'new') as condition"),
                DB::raw('COUNT(*) as units')
            )
            ->groupBy('brand_group', 'condition')
            ->orderByDesc('units')
            ->get()
            ->map(function ($row) {
                $condLabel = match ($row->condition) {
                    'second' => 'SCD',
                    'ex_ibox' => 'Ex iBox',
                    default => 'New',
                };

                return [
                    'label' => "{$row->brand_group} {$condLabel}",
                    'brand_group' => $row->brand_group,
                    'condition' => $row->condition,
                    'units' => (int) $row->units,
                ];
            })->values()->all();

        // 4. Best seller top 5 — excludes TV_EXCLUDED_BRANCH_IDS
        $bestQuery = DB::table('stock_outs')
            ->leftJoin('users', 'stock_outs.user_id', '=', 'users.id')
            ->join('stock_out_items', 'stock_outs.id', '=', 'stock_out_items.stock_out_id')
            ->join('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')
            ->join('products', 'product_details.product_id', '=', 'products.id')
            ->whereIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), SalesCalculationService::SALES_CATEGORIES)
            ->whereNull('stock_outs.deleted_at')
            ->where('products.type', 'hp')
            ->where('stock_outs.reporting_date', $date);
        $this->applyStockOutExclusion($bestQuery, $excludedIds);

        $bestSellers = $bestQuery->select(
                'products.brand as brand_name',
                'products.name as product_name',
                'product_details.storage',
                'product_details.condition',
                DB::raw('COUNT(*) as units')
            )
            ->groupBy('products.brand', 'products.name', 'product_details.storage', 'product_details.condition')
            ->orderByDesc('units')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'name' => $this->formatReadableProductName($row->brand_name, $row->product_name, $row->storage, $row->condition),
                'units' => (int) $row->units,
            ])->values()->all();

        return [
            'period' => 'today',
            'chart_mode' => 'hourly',
            'business_date' => $date,
            'window' => [
                'start_wib' => $startWib->toIso8601String(),
                'end_wib' => $endWib->toIso8601String(),
                'timezone' => SalesCalculationService::TIMEZONE_WIB,
            ],
            'metric' => 'sales_omset',
            'total_omset' => round($totalOmset, 2),
            'total_omset_bersih' => round($totalOmsetBersih, 2),
            'total_transactions' => $totalTransactions,
            'total_units' => array_sum(array_column($categories, 'units')),
            'podium' => array_values(array_filter([$top2, $top1, $top3])), // display order 2, 1, 3
            'top_3' => array_values(array_filter([$top1, $top2, $top3])),
            'hourly' => $hourly,
            'categories' => $categories,
            'best_sellers' => $bestSellers,
            'ranking' => $rankedList,
            'ranking_page_size' => self::RANKING_PAGE_SIZE,
            'ranking_total_pages' => (int) max(1, ceil(count($rankedList) / self::RANKING_PAGE_SIZE)),
            'generated_at' => now()->setTimezone(SalesCalculationService::TIMEZONE_WIB)->toIso8601String(),
        ];
    }

    /**
     * Same sketch layout payload for current_month (Bulan Ini) or previous_month (Bulan Lalu).
     *
     * @return array<string, mixed>
     */
    public function getDashboardForMonthPeriod(string $period): array
    {
        $logicalToday = Carbon::parse($this->calc->resolveBusinessDate(now()), SalesCalculationService::TIMEZONE_WIB);
        $targetMonth = $period === 'previous_month'
            ? $logicalToday->copy()->subMonthNoOverflow()
            : $logicalToday->copy();

        $startDate = $targetMonth->copy()->startOfMonth()->toDateString();
        $endDate = $targetMonth->copy()->endOfMonth()->toDateString();
        $daysInMonth = $targetMonth->daysInMonth;
        $excludedIds = $this->excludedBranchIds();

        // 1. Daily series from tv_hourly_summaries
        $dailyQuery = DB::table('tv_hourly_summaries')
            ->whereBetween('business_date', [$startDate, $endDate]);
        $this->applySummaryExclusion($dailyQuery, $excludedIds);

        $dailyRows = $dailyQuery->select(
                'business_date',
                DB::raw('SUM(sales_omset) as sales_omset'),
                DB::raw('SUM(omset_bersih) as omset_bersih'),
                DB::raw('SUM(transaction_count) as transaction_count')
            )
            ->groupBy('business_date')
            ->get()
            ->keyBy('business_date');

        $series = [];
        $totalOmset = 0.0;
        $totalOmsetBersih = 0.0;
        $totalTransactions = 0;

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $dStr = $targetMonth->copy()->day($day)->toDateString();
            $row = $dailyRows->get($dStr);
            $omset = $row ? (float) $row->sales_omset : 0.0;
            $bersih = $row ? (float) $row->omset_bersih : 0.0;
            $txCnt = $row ? (int) $row->transaction_count : 0;

            $totalOmset += $omset;
            $totalOmsetBersih += $bersih;
            $totalTransactions += $txCnt;

            $series[] = [
                'hour' => str_pad((string) $day, 2, '0', STR_PAD_LEFT),
                'date' => $dStr,
                'sales_omset' => round($omset, 2),
                'omset_bersih' => round($bersih, 2),
            ];
        }

        // 2. Branch ranking across the month
        $branchTotalsQuery = DB::table('tv_hourly_summaries')
            ->whereBetween('business_date', [$startDate, $endDate])
            ->where('location_type', 'branch');
        if (!empty($excludedIds)) {
            $branchTotalsQuery->whereNotIn('location_id', $excludedIds);
        }

        $branchTotals = $branchTotalsQuery->select(
                'location_id',
                DB::raw('SUM(sales_omset) as sales_omset'),
                DB::raw('SUM(omset_bersih) as omset_bersih'),
                DB::raw('SUM(transaction_count) as transaction_count')
            )
            ->groupBy('location_id')
            ->get()
            ->keyBy('location_id');

        $branches = $this->activeProductionBranches($excludedIds);

        $rankedList = $branches->map(function ($b) use ($branchTotals) {
            $agg = $branchTotals->get($b->id);

            return [
                'id' => (int) $b->id,
                'name' => $b->name,
                'sales_omset' => $agg ? round((float) $agg->sales_omset, 2) : 0.0,
                'omset_bersih' => $agg ? round((float) $agg->omset_bersih, 2) : 0.0,
                'transaction_count' => $agg ? (int) $agg->transaction_count : 0,
            ];
        })->sortByDesc('sales_omset')->values()->map(function ($item, $idx) {
            $item['rank'] = $idx + 1;
            return $item;
        })->all();

        $topActive = array_values(array_filter($rankedList, fn ($b) => $b['sales_omset'] > 0));
        $top1 = $topActive[0] ?? null;
        $top2 = $topActive[1] ?? null;
        $top3 = $topActive[2] ?? null;

        // 3. Unit sold per category (donut)
        $catQuery = DB::table('stock_outs')
            ->leftJoin('users', 'stock_outs.user_id', '=', 'users.id')
            ->join('stock_out_items', 'stock_outs.id', '=', 'stock_out_items.stock_out_id')
            ->join('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')
            ->join('products', 'product_details.product_id', '=', 'products.id')
            ->whereIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), SalesCalculationService::SALES_CATEGORIES)
            ->whereNull('stock_outs.deleted_at')
            ->where('products.type', 'hp')
            ->whereBetween('stock_outs.reporting_date', [$startDate, $endDate]);
        $this->applyStockOutExclusion($catQuery, $excludedIds);

        $categories = $catQuery->select(
                DB::raw("CASE WHEN (LOWER(products.brand) LIKE '%iphone%' OR LOWER(products.brand) LIKE '%apple%') THEN 'iPhone' ELSE 'Android' END as brand_group"),
                DB::raw("COALESCE(NULLIF(LOWER(product_details.condition), ''), 'new') as condition"),
                DB::raw('COUNT(*) as units')
            )
            ->groupBy('brand_group', 'condition')
            ->orderByDesc('units')
            ->get()
            ->map(function ($row) {
                $condLabel = match ($row->condition) {
                    'second' => 'SCD',
                    'ex_ibox' => 'Ex iBox',
                    default => 'New',
                };

                return [
                    'label' => "{$row->brand_group} {$condLabel}",
                    'brand_group' => $row->brand_group,
                    'condition' => $row->condition,
                    'units' => (int) $row->units,
                ];
            })->values()->all();

        // 4. Best seller top 5
        $bestQuery = DB::table('stock_outs')
            ->leftJoin('users', 'stock_outs.user_id', '=', 'users.id')
            ->join('stock_out_items', 'stock_outs.id', '=', 'stock_out_items.stock_out_id')
            ->join('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')
            ->join('products', 'product_details.product_id', '=', 'products.id')
            ->whereIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), SalesCalculationService::SALES_CATEGORIES)
            ->whereNull('stock_outs.deleted_at')
            ->where('products.type', 'hp')
            ->whereBetween('stock_outs.reporting_date', [$startDate, $endDate]);
        $this->applyStockOutExclusion($bestQuery, $excludedIds);

        $bestSellers = $bestQuery->select(
                'products.brand as brand_name',
                'products.name as product_name',
                'product_details.storage',
                'product_details.condition',
                DB::raw('COUNT(*) as units')
            )
            ->groupBy('products.brand', 'products.name', 'product_details.storage', 'product_details.condition')
            ->orderByDesc('units')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'name' => $this->formatReadableProductName($row->brand_name, $row->product_name, $row->storage, $row->condition),
                'units' => (int) $row->units,
            ])->values()->all();

        return [
            'period' => $period,
            'chart_mode' => 'daily',
            'month' => $targetMonth->format('Y-m'),
            'business_date' => $endDate,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'metric' => 'sales_omset',
            'total_omset' => round($totalOmset, 2),
            'total_omset_bersih' => round($totalOmsetBersih, 2),
            'total_transactions' => $totalTransactions,
            'total_units' => array_sum(array_column($categories, 'units')),
            'podium' => array_values(array_filter([$top2, $top1, $top3])),
            'top_3' => array_values(array_filter([$top1, $top2, $top3])),
            'hourly' => $series,
            'categories' => $categories,
            'best_sellers' => $bestSellers,
            'ranking' => $rankedList,
            'ranking_page_size' => self::RANKING_PAGE_SIZE,
            'ranking_total_pages' => (int) max(1, ceil(count($rankedList) / self::RANKING_PAGE_SIZE)),
            'generated_at' => now()->setTimezone(SalesCalculationService::TIMEZONE_WIB)->toIso8601String(),
        ];
    }

    /**
     * Secondary TV menu data for 'current' (bulan ini) or 'previous' (bulan lalu).
     *
     * @return array<string, mixed>
     */
    public function getMonthlyMenu(string $menu, string $period = 'current'): array
    {
        $logicalToday = Carbon::parse($this->calc->resolveBusinessDate(now()), SalesCalculationService::TIMEZONE_WIB);
        $targetMonth = $period === 'previous'
            ? $logicalToday->copy()->subMonthNoOverflow()
            : $logicalToday->copy();

        $startDate = $targetMonth->copy()->startOfMonth()->toDateString();
        $endDate = $targetMonth->copy()->endOfMonth()->toDateString();
        $excludedIds = $this->excludedBranchIds();

        $data = match ($menu) {
            'monthly_omset' => $this->buildMonthlyOmset($startDate, $endDate, $excludedIds),
            'best_product' => $this->buildBestProducts($startDate, $endDate, $excludedIds),
            'angkat_barang' => $this->buildAngkatBarangReport($startDate, $endDate, $excludedIds),
            'branch_summary' => $this->buildBranchSummary($startDate, $endDate, $excludedIds),
            default => [],
        };

        return [
            'menu' => $menu,
            'period' => $period === 'previous' ? 'previous' : 'current',
            'month' => $targetMonth->format('Y-m'),
            'start_date' => $startDate,
            'end_date' => $endDate,
            'data' => $data,
            'generated_at' => now()->setTimezone(SalesCalculationService::TIMEZONE_WIB)->toIso8601String(),
        ];
    }

    private function buildMonthlyOmset(string $startDate, string $endDate, array $excludedIds): array
    {
        $query = DB::table('tv_hourly_summaries')
            ->whereBetween('business_date', [$startDate, $endDate]);
        $this->applySummaryExclusion($query, $excludedIds);

        $daily = $query->select(
                'business_date',
                DB::raw('SUM(sales_omset) as sales_omset'),
                DB::raw('SUM(omset_bersih) as omset_bersih'),
                DB::raw('SUM(transaction_count) as transaction_count')
            )
            ->groupBy('business_date')
            ->orderBy('business_date')
            ->get()
            ->map(fn ($r) => [
                'date' => $r->business_date,
                'sales_omset' => round((float) $r->sales_omset, 2),
                'omset_bersih' => round((float) $r->omset_bersih, 2),
                'transaction_count' => (int) $r->transaction_count,
            ])->values()->all();

        return [
            'total_omset' => round(array_sum(array_column($daily, 'sales_omset')), 2),
            'total_omset_bersih' => round(array_sum(array_column($daily, 'omset_bersih')), 2),
            'daily' => $daily,
        ];
    }

    private function buildBestProducts(string $startDate, string $endDate, array $excludedIds): array
    {
        $query = DB::table('stock_outs')
            ->leftJoin('users', 'stock_outs.user_id', '=', 'users.id')
            ->join('stock_out_items', 'stock_outs.id', '=', 'stock_out_items.stock_out_id')
            ->join('product_details', 'stock_out_items.product_detail_id', '=', 'product_details.id')
            ->join('products', 'product_details.product_id', '=', 'products.id')
            ->whereIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), SalesCalculationService::SALES_CATEGORIES)
            ->whereNull('stock_outs.deleted_at')
            ->where('products.type', 'hp')
            ->whereBetween('stock_outs.reporting_date', [$startDate, $endDate]);
        $this->applyStockOutExclusion($query, $excludedIds);

        return $query->select(
                'products.brand as brand_name',
                'products.name as product_name',
                'product_details.storage',
                'product_details.condition',
                DB::raw('COUNT(*) as units')
            )
            ->groupBy('products.brand', 'products.name', 'product_details.storage', 'product_details.condition')
            ->orderByDesc('units')
            ->limit(20)
            ->get()
            ->map(fn ($r, $idx) => [
                'rank' => $idx + 1,
                'name' => $this->formatReadableProductName($r->brand_name, $r->product_name, $r->storage, $r->condition),
                'brand' => $r->brand_name,
                'condition' => $r->condition,
                'units' => (int) $r->units,
            ])->values()->all();
    }

    private function buildAngkatBarangReport(string $startDate, string $endDate, array $excludedIds): array
    {
        $query = DB::table('tv_hourly_summaries')
            ->join('branches', 'tv_hourly_summaries.branch_id', '=', 'branches.id')
            ->whereBetween('tv_hourly_summaries.business_date', [$startDate, $endDate])
            ->where('tv_hourly_summaries.location_type', 'branch')
            ->where('tv_hourly_summaries.ab_count', '>', 0);

        if (!empty($excludedIds)) {
            $query->whereNotIn('tv_hourly_summaries.branch_id', $excludedIds);
        }

        $rows = $query->select(
                'branches.id',
                'branches.name',
                DB::raw('SUM(tv_hourly_summaries.ab_count) as ab_count'),
                DB::raw('SUM(tv_hourly_summaries.ab_amount) as ab_amount')
            )
            ->groupBy('branches.id', 'branches.name')
            ->orderByDesc('ab_amount')
            ->get()
            ->map(fn ($r) => [
                'branch_id' => (int) $r->id,
                'branch_name' => $r->name,
                'ab_count' => (int) $r->ab_count,
                'ab_amount' => round((float) $r->ab_amount, 2),
            ])->values()->all();

        return [
            'total_count' => array_sum(array_column($rows, 'ab_count')),
            'total_amount' => round(array_sum(array_column($rows, 'ab_amount')), 2),
            'branches' => $rows,
        ];
    }

    private function buildBranchSummary(string $startDate, string $endDate, array $excludedIds): array
    {
        $totalsQuery = DB::table('tv_hourly_summaries')
            ->whereBetween('business_date', [$startDate, $endDate])
            ->where('location_type', 'branch');
        if (!empty($excludedIds)) {
            $totalsQuery->whereNotIn('location_id', $excludedIds);
        }

        $totals = $totalsQuery->select(
                'location_id',
                DB::raw('SUM(sales_omset) as sales_omset'),
                DB::raw('SUM(omset_bersih) as omset_bersih'),
                DB::raw('SUM(transaction_count) as transaction_count'),
                DB::raw('SUM(unit_count) as unit_count'),
                DB::raw('SUM(refund_amount) as refund_amount'),
                DB::raw('SUM(ab_amount) as ab_amount')
            )
            ->groupBy('location_id')
            ->get()
            ->keyBy('location_id');

        $branches = $this->activeProductionBranches($excludedIds);

        return $branches->map(function ($b) use ($totals) {
            $t = $totals->get($b->id);

            return [
                'id' => (int) $b->id,
                'name' => $b->name,
                'sales_omset' => $t ? round((float) $t->sales_omset, 2) : 0.0,
                'omset_bersih' => $t ? round((float) $t->omset_bersih, 2) : 0.0,
                'transaction_count' => $t ? (int) $t->transaction_count : 0,
                'unit_count' => $t ? (int) $t->unit_count : 0,
                'refund_amount' => $t ? round((float) $t->refund_amount, 2) : 0.0,
                'ab_amount' => $t ? round((float) $t->ab_amount, 2) : 0.0,
            ];
        })->sortByDesc('sales_omset')->values()->map(function ($item, $idx) {
            $item['rank'] = $idx + 1;
            return $item;
        })->all();
    }

    /**
     * Exclude configured branch IDs from tv_hourly_summaries queries while keeping online shops.
     */
    private function applySummaryExclusion($query, array $excludedIds): void
    {
        if (empty($excludedIds)) {
            return;
        }

        $query->where(function ($q) use ($excludedIds) {
            $q->where('location_type', '!=', 'branch')
              ->orWhereNotIn('location_id', $excludedIds);
        });
    }

    /**
     * Exclude configured branch IDs from stock_outs queries joined with users.
     */
    private function applyStockOutExclusion($query, array $excludedIds): void
    {
        if (empty($excludedIds)) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($excludedIds), '?'));
        $query->whereRaw(
            "(COALESCE(stock_outs.branch_id, users.branch_id) IS NULL OR COALESCE(stock_outs.branch_id, users.branch_id) NOT IN ({$placeholders}))",
            $excludedIds
        );
    }

    /**
     * Active branches excluding IDs in TV_EXCLUDED_BRANCH_IDS.
     */
    private function activeProductionBranches(array $excludedIds)
    {
        $query = DB::table('branches')
            ->where('is_active', true)
            ->select('id', 'name');

        if (!empty($excludedIds)) {
            $query->whereNotIn('id', $excludedIds);
        }

        return $query->get();
    }

    /**
     * Format full readable product label strictly from DB brand/name/storage/condition.
     */
    private function formatReadableProductName(?string $brand, ?string $name, ?string $storage, ?string $condition): string
    {
        $brandClean = trim((string) ($brand ?? ''));
        $nameClean = trim((string) ($name ?? ''));
        $storageClean = $storage ? preg_replace('/\s+/', '', trim($storage)) : '';
        $condLabel = match (strtolower(trim((string) ($condition ?? 'new')))) {
            'second' => 'Second',
            'ex_ibox' => 'Ex iBox',
            'new' => 'New',
            default => ucfirst(strtolower(trim((string) $condition))),
        };

        $fullName = $nameClean;
        if ($brandClean !== '' && !str_starts_with(strtolower($nameClean), strtolower($brandClean))) {
            $fullName = trim("{$brandClean} {$nameClean}");
        }

        return implode(' ', array_filter([$fullName, $storageClean, $condLabel]));
    }
}
