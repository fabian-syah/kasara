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
        'reporting_date',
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

        // If reporting_date, created_at, or branch_id changed, recompute the OLD effective bucket
        // as well so stale totals are cleared out.
        if ($stockOut->wasChanged(['reporting_date', 'created_at', 'branch_id'])) {
            $oldDate = $this->calc->resolveEffectiveBusinessDate(
                $stockOut->getOriginal('reporting_date'),
                $stockOut->getOriginal('created_at')
            );
            $oldBranchId = $stockOut->getOriginal('branch_id');
            if ($oldDate) {
                $this->safeDispatch(
                    $oldDate,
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
        $businessDate = $this->calc->resolveEffectiveBusinessDate(
            $stockOut->reporting_date,
            $stockOut->created_at
        );
        if (!$businessDate) {
            return;
        }

        $branchId = $stockOut->branch_id ? (int) $stockOut->branch_id : null;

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
