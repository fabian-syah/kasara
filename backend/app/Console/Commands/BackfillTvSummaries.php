<?php

namespace App\Console\Commands;

use App\Services\Report\SalesCalculationService;
use App\Services\TvDashboard\TvDashboardService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class BackfillTvSummaries extends Command
{
    protected $signature = 'tv:backfill
        {--from= : Start business_date (YYYY-MM-DD)}
        {--to= : End business_date (YYYY-MM-DD)}
        {--days=7 : Number of trailing business days when --from is omitted}
        {--branch= : Optional single branch_id to recompute}';

    protected $description = 'Idempotently recompute tv_hourly_summaries per business_date (05:00-05:00 WIB) and branch';

    public function handle(TvDashboardService $service, SalesCalculationService $calc): int
    {
        $todayBusiness = Carbon::parse($calc->resolveBusinessDate(now()), SalesCalculationService::TIMEZONE_WIB);
        $to = $this->option('to') ? Carbon::parse($this->option('to')) : $todayBusiness;
        $days = max(1, (int) $this->option('days'));
        $from = $this->option('from')
            ? Carbon::parse($this->option('from'))
            : $to->copy()->subDays($days - 1);

        $branchId = $this->option('branch') !== null ? (int) $this->option('branch') : null;

        if ($from->gt($to)) {
            $this->error('--from cannot be after --to.');
            return self::FAILURE;
        }

        $cursor = $from->copy();
        $totalBuckets = 0;

        while ($cursor->lte($to)) {
            $dateStr = $cursor->toDateString();
            $buckets = $service->recomputeBusinessDate($dateStr, $branchId);
            $totalBuckets += $buckets;
            $this->info("[{$dateStr}] recomputed {$buckets} hourly bucket(s).");
            $cursor->addDay();
        }

        $this->info("Done. Total buckets written: {$totalBuckets}.");
        return self::SUCCESS;
    }
}
