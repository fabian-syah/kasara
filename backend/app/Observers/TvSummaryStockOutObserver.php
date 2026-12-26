<?php

namespace App\Observers;

use App\Jobs\RecomputeTvSummaryJob;
use App\Models\StockOut;
use App\Services\Report\SalesCalculationService;
use Illuminate\Support\Facades\Log;
use Throwable;

class TvSummaryStockOutObserver
{
    private const TRACKED_FIELDS = [
        'branch_id',
        'online_shop_id',
        'created_at',
        'deleted_at',
        'category',
        'sub_category',
        'selling_price',
        'paid_amount',
        'dp_amount',
        'total_discount',
        'split_payments',
        'notes',
        'sales_account',
        'receipt_id',
    ];

    public function __construct(
        private readonly SalesCalculationService $calc
    ) {
    }

    public function created(StockOut $stockOut): void
    {
        $this->dispatchForModel($stockOut, 'created');
    }

    public function updated(StockOut $stockOut): void
    {
        if (!$stockOut->wasChanged(self::TRACKED_FIELDS)) {
            return;
        }

        // If created_at or branch_id changed, recompute the OLD bucket first so stale totals clear out.
        if ($stockOut->wasChanged(['created_at', 'branch_id'])) {
            $oldCreatedAt = $stockOut->getOriginal('created_at');
            $oldBranchId = $stockOut->getOriginal('branch_id');
            if ($oldCreatedAt) {
                $this->safeDispatch(
                    $this->calc->resolveBusinessDate($oldCreatedAt),
                    $oldBranchId ? (int) $oldBranchId : null,
                    'moved_from'
                );
            }
        }

        $this->dispatchForModel($stockOut, 'updated');
    }

    public function deleted(StockOut $stockOut): void
    {
        $this->dispatchForModel($stockOut, 'deleted');
    }

    public function restored(StockOut $stockOut): void
    {
        $this->dispatchForModel($stockOut, 'restored');
    }

    private function dispatchForModel(StockOut $stockOut, string $reason): void
    {
        if (!$stockOut->created_at) {
            return;
        }

        $branchId = $stockOut->branch_id ? (int) $stockOut->branch_id : null;
        $businessDate = $this->calc->resolveBusinessDate($stockOut->created_at);

        $this->safeDispatch($businessDate, $branchId, $reason);
    }

    private function safeDispatch(string $businessDate, ?int $branchId, string $reason): void
    {
        try {
            RecomputeTvSummaryJob::dispatchSafe($businessDate, $branchId, $reason);
        } catch (Throwable $e) {
            Log::warning('TV observer dispatch failed (non-fatal)', [
                'business_date' => $businessDate,
                'branch_id' => $branchId,
                'reason' => $reason,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
