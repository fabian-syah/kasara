<?php

namespace App\Jobs;

use App\Events\TvDashboardUpdated;
use App\Services\TvDashboard\TvDashboardService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecomputeTvSummaryJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Seconds before the unique lock automatically expires if a worker crashes.
     */
    public int $uniqueFor = 120;

    public int $tries = 5;

    /**
     * Backoff seconds between retries when the bucket lock is busy.
     *
     * @var int[]
     */
    public array $backoff = [3, 5, 10, 15];

    public function __construct(
        public string $businessDate,
        public ?int $branchId = null,
        public string $reason = 'mutation'
    ) {
    }

    public function uniqueId(): string
    {
        $branchKey = $this->branchId !== null ? (string) $this->branchId : 'all';
        return "tv-summary:{$this->businessDate}:{$branchKey}";
    }

    public function handle(TvDashboardService $service): void
    {
        $branchKey = $this->branchId !== null ? (string) $this->branchId : 'all';
        $lockKey = "tv-summary-lock:{$this->businessDate}:{$branchKey}";

        $lock = Cache::lock($lockKey, 60);
        if (!$lock->get()) {
            // Another worker is recomputing this exact (business_date, branch_id);
            // re-queue with backoff so the latest committed state is still recomputed.
            $this->release(5);
            return;
        }

        try {
            $service->recomputeBusinessDate($this->businessDate, $this->branchId);
        } finally {
            optional($lock)->release();
        }

        try {
            event(new TvDashboardUpdated($this->businessDate, $this->branchId, $this->reason));
        } catch (Throwable $e) {
            // Reverb failure must never fail the job or break cashier flows.
            Log::warning('TV Reverb broadcast failed', [
                'business_date' => $this->businessDate,
                'branch_id' => $this->branchId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Safely dispatch after DB commit. Failures in queue/Redis/Reverb are logged
     * and swallowed so cashier transactions are never aborted.
     */
    public static function dispatchSafe(string $businessDate, ?int $branchId = null, string $reason = 'mutation'): void
    {
        DB::afterCommit(static function () use ($businessDate, $branchId, $reason): void {
            try {
                self::dispatch($businessDate, $branchId, $reason);
            } catch (Throwable $e) {
                Log::warning('TV summary job dispatch failed (non-fatal)', [
                    'business_date' => $businessDate,
                    'branch_id' => $branchId,
                    'reason' => $reason,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }
}
