<?php

namespace App\Console\Commands;

use App\Services\Report\SalesCalculationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only audit of legacy transaction data for TV Dashboard reconciliation.
 * Never modifies any row.
 */
class AuditTvLegacyData extends Command
{
    protected $signature = 'tv:audit-legacy
        {--from=2026-11-01 : Optional start date (YYYY-MM-DD) for detailed checks}
        {--to= : Optional end date (YYYY-MM-DD)}';

    protected $description = 'Read-only audit of stock_outs categories, null/negative values, edits/deletes, and row counts';

    public function handle(): int
    {
        $from = $this->option('from');
        $to = $this->option('to');

        $this->info('=== 1. ROW COUNTS (for backup restore verification) ===');
        foreach (['stock_outs', 'stock_out_items', 'stock_out_non_hp_items', 'tukar_tambahs', 'downgrades', 'branches', 'online_shops'] as $table) {
            $count = DB::table($table)->count();
            $this->line(sprintf('  %-26s : %d', $table, $count));
        }

        $known = array_map(
            fn ($c) => strtolower(str_replace(' ', '_', $c)),
            array_merge(SalesCalculationService::SALES_CATEGORIES_EXTENDED, ['cancel_penjualan'])
        );
        $known = array_values(array_unique($known));

        $baseScope = function () use ($from, $to) {
            $q = DB::table('stock_outs');
            if ($from) {
                $q->where('created_at', '>=', $from . ' 00:00:00');
            }
            if ($to) {
                $q->where('created_at', '<=', $to . ' 23:59:59');
            }
            return $q;
        };

        $this->newLine();
        $this->info('=== 2. UNRECOGNIZED CATEGORIES (active rows) ===');
        $unrecognized = $baseScope()
            ->whereNull('deleted_at')
            ->selectRaw("LOWER(REPLACE(COALESCE(category, '(null)'), ' ', '_')) as cat, COUNT(*) as cnt, COALESCE(SUM(selling_price), 0) as sum_price")
            ->groupByRaw("LOWER(REPLACE(COALESCE(category, '(null)'), ' ', '_'))")
            ->get()
            ->filter(fn ($r) => !in_array($r->cat, $known, true))
            ->values();

        if ($unrecognized->isEmpty()) {
            $this->line('  None.');
        } else {
            foreach ($unrecognized as $r) {
                $this->line(sprintf('  %-28s : %6d rows | sum(selling_price)=%.2f', $r->cat, $r->cnt, $r->sum_price));
            }
        }

        $this->newLine();
        $this->info('=== 3. NULL / ZERO / NEGATIVE VALUES (active rows) ===');
        $anomalies = [
            'selling_price IS NULL' => $baseScope()->whereNull('deleted_at')->whereNull('selling_price')->count(),
            'selling_price < 0' => $baseScope()->whereNull('deleted_at')->where('selling_price', '<', 0)->count(),
            'selling_price = 0' => $baseScope()->whereNull('deleted_at')->where('selling_price', '=', 0)->count(),
            'paid_amount IS NULL' => $baseScope()->whereNull('deleted_at')->whereNull('paid_amount')->count(),
            'paid_amount < 0' => $baseScope()->whereNull('deleted_at')->where('paid_amount', '<', 0)->count(),
            'created_at IS NULL' => $baseScope()->whereNull('deleted_at')->whereNull('created_at')->count(),
            'no branch & no online_shop' => $baseScope()
                ->leftJoin('users', 'stock_outs.user_id', '=', 'users.id')
                ->whereNull('stock_outs.deleted_at')
                ->whereNull(DB::raw('COALESCE(stock_outs.branch_id, users.branch_id)'))
                ->whereNull(DB::raw('COALESCE(stock_outs.online_shop_id, users.online_shop_id)'))
                ->count(),
        ];
        foreach ($anomalies as $label => $cnt) {
            $this->line(sprintf('  %-28s : %d', $label, $cnt));
        }

        $this->newLine();
        $this->info('=== 4. EDITED / SOFT-DELETED TRANSACTIONS ===');
        $edited = $baseScope()->whereNull('deleted_at')->whereColumn('updated_at', '>', 'created_at')->count();
        $deleted = $baseScope()->whereNotNull('deleted_at')->count();
        $this->line(sprintf('  %-28s : %d', 'updated_at > created_at', $edited));
        $this->line(sprintf('  %-28s : %d', 'deleted_at IS NOT NULL', $deleted));

        return self::SUCCESS;
    }
}
