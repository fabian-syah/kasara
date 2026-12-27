<?php

namespace App\Console\Commands;

use App\Services\Report\SalesCalculationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only verification command comparing tv_hourly_summaries against
 * getRankingReport logic for every location (branch + online_shop) per business_date.
 */
class VerifyTvSummaries extends Command
{
    protected $signature = 'tv:verify
        {--from= : Start business_date (YYYY-MM-DD)}
        {--to= : End business_date (YYYY-MM-DD)}
        {--tolerance=0.01 : Rounding tolerance in Rupiah}';

    protected $description = 'Read-only comparison of tv_hourly_summaries vs getRankingReport for all locations per business_date';

    public function handle(SalesCalculationService $calc): int
    {
        $todayBusiness = Carbon::parse($calc->resolveBusinessDate(now()), SalesCalculationService::TIMEZONE_WIB);
        $to = $this->option('to') ? Carbon::parse($this->option('to')) : $todayBusiness;
        $from = $this->option('from') ? Carbon::parse($this->option('from')) : $to->copy()->subDays(6);
        $tolerance = (float) $this->option('tolerance');

        if ($from->gt($to)) {
            $this->error('--from cannot be after --to.');
            return self::FAILURE;
        }

        $branchNames = DB::table('branches')->pluck('name', 'id');
        $shopNames = DB::table('online_shops')->pluck('name', 'id');

        $grandTvOmset = 0.0;
        $grandRankingOmset = 0.0;
        $grandTvBersih = 0.0;
        $grandRankingBersih = 0.0;
        $totalDiffRows = 0;

        $excludedBranchIds = array_values(array_filter(
            array_map('intval', (array) config('kasara.tv_excluded_branch_ids', [69])),
            fn (int $id) => $id > 0
        ));

        $cursor = $from->copy();
        while ($cursor->lte($to)) {
            $dateStr = $cursor->toDateString();

            // 1. TV summary totals per location (excluding TV_EXCLUDED_BRANCH_IDS)
            $tvQuery = DB::table('tv_hourly_summaries')
                ->where('business_date', $dateStr);
            if (!empty($excludedBranchIds)) {
                $tvQuery->where(function ($q) use ($excludedBranchIds) {
                    $q->where('location_type', '!=', 'branch')
                      ->orWhereNotIn('location_id', $excludedBranchIds);
                });
            }
            $tvRows = $tvQuery->select(
                    'location_type',
                    'location_id',
                    DB::raw('SUM(sales_omset) as sales_omset'),
                    DB::raw('SUM(omset_bersih) as omset_bersih')
                )
                ->groupBy('location_type', 'location_id')
                ->get()
                ->keyBy(fn ($r) => "{$r->location_type}|{$r->location_id}");

            // 2. getRankingReport calculation for the same reporting_date (excluding TV_EXCLUDED_BRANCH_IDS)
            $rankingTotals = $this->computeRankingTotalsForDate($dateStr, $calc, $excludedBranchIds);

            $allKeys = $tvRows->keys()->merge(array_keys($rankingTotals))->unique()->sort()->values();

            $dayTvOmset = 0.0;
            $dayRankOmset = 0.0;
            $dayTvBersih = 0.0;
            $dayRankBersih = 0.0;
            $dayMismatches = [];

            foreach ($allKeys as $key) {
                [$locType, $locId] = explode('|', $key);
                $locIdInt = (int) $locId;

                $tvOmset = $tvRows->has($key) ? (float) $tvRows->get($key)->sales_omset : 0.0;
                $tvBersih = $tvRows->has($key) ? (float) $tvRows->get($key)->omset_bersih : 0.0;
                $rankOmset = (float) ($rankingTotals[$key]['sales_omset'] ?? 0.0);
                $rankBersih = (float) ($rankingTotals[$key]['omset_bersih'] ?? 0.0);

                $dayTvOmset += $tvOmset;
                $dayRankOmset += $rankOmset;
                $dayTvBersih += $tvBersih;
                $dayRankBersih += $rankBersih;

                $diffOmset = $tvOmset - $rankOmset;
                $diffBersih = $tvBersih - $rankBersih;

                if (abs($diffOmset) > $tolerance || abs($diffBersih) > $tolerance) {
                    $name = $locType === 'branch'
                        ? ($branchNames[$locIdInt] ?? "Branch #{$locIdInt}")
                        : ($shopNames[$locIdInt] ?? "OnlineShop #{$locIdInt}");

                    $dayMismatches[] = [
                        'key' => $key,
                        'name' => $name,
                        'tv_omset' => $tvOmset,
                        'rank_omset' => $rankOmset,
                        'diff_omset' => $diffOmset,
                        'tv_bersih' => $tvBersih,
                        'rank_bersih' => $rankBersih,
                        'diff_bersih' => $diffBersih,
                    ];
                }
            }

            $grandTvOmset += $dayTvOmset;
            $grandRankingOmset += $dayRankOmset;
            $grandTvBersih += $dayTvBersih;
            $grandRankingBersih += $dayRankBersih;

            if (!empty($dayMismatches)) {
                $totalDiffRows += count($dayMismatches);
                $this->warn("[{$dateStr}] " . count($dayMismatches) . " mismatch(es):");
                foreach ($dayMismatches as $m) {
                    $this->line(sprintf(
                        '  %-28s | omset TV=%14.2f Rank=%14.2f (diff=%+12.2f) | bersih TV=%14.2f Rank=%14.2f (diff=%+12.2f)',
                        $m['name'],
                        $m['tv_omset'],
                        $m['rank_omset'],
                        $m['diff_omset'],
                        $m['tv_bersih'],
                        $m['rank_bersih'],
                        $m['diff_bersih']
                    ));
                }
            } else {
                $this->info(sprintf(
                    '[%s] OK — 0 mismatches | omset TV=%14.2f Rank=%14.2f',
                    $dateStr,
                    $dayTvOmset,
                    $dayRankOmset
                ));
            }

            $cursor->addDay();
        }

        $this->newLine();
        $this->info('=== SUMMARY ===');
        $this->line(sprintf('  Total TV sales_omset      : %16.2f', $grandTvOmset));
        $this->line(sprintf('  Total Ranking sales_omset : %16.2f', $grandRankingOmset));
        $this->line(sprintf('  Diff sales_omset          : %+16.2f', $grandTvOmset - $grandRankingOmset));
        $this->line(sprintf('  Total TV omset_bersih     : %16.2f', $grandTvBersih));
        $this->line(sprintf('  Total Ranking omset_bersih: %16.2f', $grandRankingBersih));
        $this->line(sprintf('  Diff omset_bersih         : %+16.2f', $grandTvBersih - $grandRankingBersih));
        $this->line(sprintf('  Total mismatch rows       : %d', $totalDiffRows));

        return self::SUCCESS;
    }

    /**
     * Exact equivalent of ReportController::getRankingReport aggregation for one reporting_date.
     *
     * @return array<string, array{sales_omset: float, omset_bersih: float}>
     */
    private function computeRankingTotalsForDate(string $dateStr, SalesCalculationService $calc, array $excludedBranchIds = []): array
    {
        $totals = [];

        $query = DB::table('stock_outs')
            ->leftJoin('users', 'stock_outs.user_id', '=', 'users.id')
            ->whereIn(DB::raw("LOWER(REPLACE(stock_outs.category, ' ', '_'))"), SalesCalculationService::SALES_CATEGORIES_EXTENDED)
            ->whereNull('stock_outs.deleted_at')
            ->where('stock_outs.reporting_date', $dateStr);

        if (!empty($excludedBranchIds)) {
            $placeholders = implode(',', array_fill(0, count($excludedBranchIds), '?'));
            $query->whereRaw(
                "(COALESCE(stock_outs.branch_id, users.branch_id) IS NULL OR COALESCE(stock_outs.branch_id, users.branch_id) NOT IN ({$placeholders}))",
                $excludedBranchIds
            );
        }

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
                DB::raw('COALESCE(stock_outs.branch_id, users.branch_id) as branch_id'),
                DB::raw('COALESCE(stock_outs.online_shop_id, users.online_shop_id) as online_shop_id')
            )
            ->orderBy('stock_outs.id')
            ->chunk(2000, function ($rows) use (&$totals, $calc) {
                $receiptIds = $rows->pluck('receipt_id')->filter()->unique();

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

                foreach ($rows as $tx) {
                    $metrics = $calc->calculateTransactionMetrics($tx, $ttData, $dgData);
                    if ($metrics === null) {
                        continue;
                    }

                    $isBranch = !empty($tx->branch_id);
                    $key = $isBranch
                        ? 'branch|' . (int) $tx->branch_id
                        : 'online_shop|' . (int) ($tx->online_shop_id ?? 0);

                    if (!isset($totals[$key])) {
                        $totals[$key] = ['sales_omset' => 0.0, 'omset_bersih' => 0.0];
                    }

                    $totals[$key]['sales_omset'] += $metrics['sales_omset'];
                    $totals[$key]['omset_bersih'] += $metrics['omset_bersih'];
                }
            });

        return $totals;
    }
}
