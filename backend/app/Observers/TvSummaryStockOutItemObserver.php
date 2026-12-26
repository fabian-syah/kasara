<?php

namespace App\Observers;

use App\Jobs\RecomputeTvSummaryJob;
use App\Services\Report\SalesCalculationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Observes StockOutItem mutations so unit counts and hourly buckets stay synced
 * after DB commit.
 */
class TvSummaryStockOutItemObserver
{
    public function __construct(
        private readonly SalesCalculationService $calc
    ) {
    }

    public function created(Model $model): void
    {
        $this->dispatchByStockOutId($model->getAttribute('stock_out_id'), 'item_created');
    }

    public function updated(Model $model): void
    {
        if ($model->wasChanged('stock_out_id')) {
            $this->dispatchByStockOutId($model->getOriginal('stock_out_id'), 'item_moved_from');
        }

        $this->dispatchByStockOutId($model->getAttribute('stock_out_id'), 'item_updated');
    }

    public function deleted(Model $model): void
    {
        $this->dispatchByStockOutId($model->getAttribute('stock_out_id'), 'item_deleted');
    }

    public function restored(Model $model): void
    {
        $this->dispatchByStockOutId($model->getAttribute('stock_out_id'), 'item_restored');
    }

    private function dispatchByStockOutId(mixed $stockOutId, string $reason): void
    {
        if (!$stockOutId) {
            return;
        }

        try {
            $parent = DB::table('stock_outs')
                ->where('id', $stockOutId)
                ->select('branch_id', 'reporting_date', 'created_at')
                ->first();

            if (!$parent) {
                return;
            }

            $businessDate = $this->calc->resolveEffectiveBusinessDate(
                $parent->reporting_date,
                $parent->created_at
            );
            if (!$businessDate) {
                return;
            }

            RecomputeTvSummaryJob::dispatchSafe(
                $businessDate,
                $parent->branch_id ? (int) $parent->branch_id : null,
                $reason
            );
        } catch (Throwable $e) {
            Log::warning('TV stock_out_item observer dispatch failed (non-fatal)', [
                'stock_out_id' => $stockOutId,
                'reason' => $reason,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
