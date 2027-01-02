<?php

namespace App\Observers;

use App\Jobs\RecomputeTvSummaryJob;
use App\Services\Report\SalesCalculationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Observes TukarTambah and Downgrade models and schedules an idempotent TV summary
 * recompute for the parent StockOut's business_date + branch_id after DB commit.
 */
class TvSummaryExchangeObserver
{
    private const TRACKED_FIELDS = [
        'receipt_id',
        'outgoing_price',
        'incoming_cost_price',
        'deleted_at',
    ];

    public function __construct(
        private readonly SalesCalculationService $calc
    ) {
    }

    public function created(Model $model): void
    {
        $this->dispatchByReceiptId($model->getAttribute('receipt_id'), 'exchange_created');
    }

    public function updated(Model $model): void
    {
        if (!$model->wasChanged(self::TRACKED_FIELDS)) {
            return;
        }

        if ($model->wasChanged('receipt_id')) {
            $this->dispatchByReceiptId($model->getOriginal('receipt_id'), 'exchange_moved_from');
        }

        $this->dispatchByReceiptId($model->getAttribute('receipt_id'), 'exchange_updated');
    }

    public function deleted(Model $model): void
    {
        $this->dispatchByReceiptId($model->getAttribute('receipt_id'), 'exchange_deleted');
    }

    public function restored(Model $model): void
    {
        $this->dispatchByReceiptId($model->getAttribute('receipt_id'), 'exchange_restored');
    }

    private function dispatchByReceiptId(?string $receiptId, string $reason): void
    {
        if (!$receiptId) {
            return;
        }

        try {
            $parents = DB::table('stock_outs')
                ->where('receipt_id', $receiptId)
                ->select('branch_id', 'reporting_date', 'created_at')
                ->get();

            foreach ($parents as $parent) {
                $businessDate = $this->calc->resolveEffectiveBusinessDate(
                    $parent->reporting_date,
                    $parent->created_at
                );
                if (!$businessDate) {
                    continue;
                }
                RecomputeTvSummaryJob::dispatchSafe(
                    $businessDate,
                    $parent->branch_id ? (int) $parent->branch_id : null,
                    $reason
                );
            }
        } catch (Throwable $e) {
            Log::warning('TV exchange observer dispatch failed (non-fatal)', [
                'receipt_id' => $receiptId,
                'reason' => $reason,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
