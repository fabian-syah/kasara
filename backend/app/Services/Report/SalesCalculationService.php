<?php

namespace App\Services\Report;

use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Single source of truth for Kasara sales/omset calculation formulas
 * shared between ReportController::getRankingReport and TvDashboardService.
 */
class SalesCalculationService
{
    public const TIMEZONE_WIB = 'Asia/Jakarta';
    public const BUSINESS_DAY_CUTOFF_HOUR = 5;

    public const SALES_CATEGORIES = [
        'shopee',
        'orderan_online',
        'penjualan_offline',
        'penjualan_store',
        'penjualan_online_toko',
        'bundling',
        'tukar_unit',
        'tukar_tambah',
        'downgrade',
        'angkat_barang',
        'brand_ambassador',
        'event_/_sponsorship',
        'event_sponsorship',
        'pos',
        'sale',
        'SALE',
        'POS',
        'Sale',
        'Pos',
        'PENJUALAN_STORE',
        'Penjualan_Store',
        'pelunasan_dp',
        'dp',
    ];

    public const SALES_CATEGORIES_EXTENDED = [
        'shopee',
        'orderan_online',
        'penjualan_offline',
        'penjualan_store',
        'penjualan_online_toko',
        'bundling',
        'tukar_unit',
        'tukar_tambah',
        'downgrade',
        'angkat_barang',
        'brand_ambassador',
        'event_/_sponsorship',
        'event_sponsorship',
        'pos',
        'sale',
        'SALE',
        'POS',
        'Sale',
        'Pos',
        'PENJUALAN_STORE',
        'Penjualan_Store',
        'pelunasan_dp',
        'dp',
        'refund',
        'balancing',
        'refund_dp',
    ];

    /**
     * Resolve TV business_date strictly as date of (WIB time - 5 hours) for ALL branches,
     * including WITA/WIT branches.
     */
    public function resolveBusinessDate(string|\DateTimeInterface $timestamp): string
    {
        return Carbon::parse($timestamp)
            ->setTimezone(self::TIMEZONE_WIB)
            ->subHours(self::BUSINESS_DAY_CUTOFF_HOUR)
            ->toDateString();
    }

    /**
     * Effective business date matching ReportController::getRankingReport:
     * strictly uses reporting_date when present, falling back to (created_at WIB - 5h).
     */
    public function resolveEffectiveBusinessDate(?string $reportingDate, string|\DateTimeInterface|null $createdAt): ?string
    {
        if (!empty($reportingDate)) {
            return substr(trim($reportingDate), 0, 10);
        }

        if ($createdAt !== null) {
            return $this->resolveBusinessDate($createdAt);
        }

        return null;
    }

    /**
     * Resolve hour (0..23) in WIB (Asia/Jakarta).
     */
    public function resolveHourWib(string|\DateTimeInterface $timestamp): int
    {
        return (int) Carbon::parse($timestamp)
            ->setTimezone(self::TIMEZONE_WIB)
            ->format('G');
    }

    /**
     * Return [start, end] Carbon boundaries in WIB for a given business_date (05:00:00 -> next day 04:59:59).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function businessDateWindow(string $businessDate): array
    {
        $start = Carbon::parse($businessDate, self::TIMEZONE_WIB)
            ->setTime(self::BUSINESS_DAY_CUTOFF_HOUR, 0, 0);
        $end = $start->copy()->addDay()->subSecond();

        return [$start, $end];
    }

    /**
     * Exact transaction metric calculation extracted from ReportController::getRankingReport.
     * Returns null when the row should be skipped (e.g. cancel_penjualan).
     *
     * @param object     $tx     StockOut row with category, sub_category, selling_price, paid_amount, split_payments, notes, sales_account, receipt_id
     * @param Collection $ttData Grouped tukar_tambahs collection keyed by receipt_id
     * @param Collection $dgData Grouped downgrades collection keyed by receipt_id
     * @return array<string, mixed>|null
     */
    public function calculateTransactionMetrics(object $tx, Collection $ttData, Collection $dgData): ?array
    {
        $cat = strtolower(str_replace(' ', '_', $tx->category ?? ''));
        if ($cat === 'cancel_penjualan') {
            return null;
        }

        $subCat = strtolower($tx->sub_category ?? '');
        $notes = strtolower($tx->notes ?? '');
        $sa = strtolower($tx->sales_account ?? '');

        $saleType = 'ignored';
        if ($cat === 'tukar_tambah') {
            $saleType = 'tukar_tambah';
        } elseif (in_array($cat, ['shopee', 'orderan_online', 'penjualan_offline', 'penjualan_store', 'penjualan_online_toko', 'pos', 'sale', 'bundling', 'brand_ambassador', 'event_/_sponsorship', 'event_sponsorship', 'dp', 'pelunasan_dp'], true)) {
            $saleType = 'base_sale';
        } elseif (str_contains($notes, 'barang angkat') || str_contains($notes, 'angkat barang') || str_contains($notes, 'angkat_barang') || str_contains($sa, 'barang angkat') || str_contains($sa, 'angkat barang') || str_contains($sa, 'angkat_barang') || $cat === 'angkat_barang') {
            $saleType = 'angkat_barang';
        } elseif ($cat === 'downgrade' || str_contains($notes, 'downgrade') || str_contains($sa, 'downgrade')) {
            $saleType = 'downgrade';
        } elseif ($cat === 'refund' || str_contains($notes, 'refund') || str_contains($sa, 'refund')) {
            $saleType = 'refund';
        } elseif ($cat === 'balancing') {
            $saleType = 'balancing';
        } elseif ($cat === 'refund_dp' || str_contains($notes, 'refund dp') || str_contains($sa, 'refund dp')) {
            $saleType = 'refund_dp';
        }

        $price = $cat === 'balancing'
            ? (float) ($tx->selling_price ?? 0)
            : (in_array($cat, ['dp', 'pelunasan_dp'], true)
                ? max(0, abs((float) ($tx->paid_amount ?? 0)))
                : max(0, abs((float) ($tx->selling_price ?? 0))));

        $spTotal = 0.0;
        if (!empty($tx->split_payments)) {
            $sData = is_string($tx->split_payments) ? json_decode($tx->split_payments, true) : $tx->split_payments;
            if (is_array($sData)) {
                foreach ($sData as $sp) {
                    $amt = abs((float) ($sp['amount'] ?? 0));
                    if ($cat === 'balancing' && $price < 0) {
                        $amt = -$amt;
                    }
                    $spTotal += $amt;
                }
            }
        }

        // Omset strictly follows actual received payments (spTotal) over database selling_price.
        // If spTotal exceeds price, it means there is change (kembalian), so cap it at price.
        $effectivePrice = ($spTotal > 0 && $cat !== 'balancing') ? min($spTotal, $price) : $price;

        $txOmset = 0.0;
        $txOmsetBersih = 0.0;
        $isTransaction = false;
        $isDp = false;
        $isPelunasanDp = false;
        $isBalancingPenjualan = false;
        $isBalancingPembayaran = false;
        $isRefund = false;
        $isAb = false;
        $refundAmt = 0.0;
        $abAmt = 0.0;

        if ($saleType === 'base_sale' || $saleType === 'balancing') {
            $txOmset = $effectivePrice;
            $txOmsetBersih = $effectivePrice;
            $isTransaction = true;
            if ($cat === 'dp') {
                $isDp = true;
            } elseif ($cat === 'pelunasan_dp') {
                $isPelunasanDp = true;
            } elseif ($subCat === 'balancing_penjualan_terlewat') {
                $isBalancingPenjualan = true;
            } elseif ($subCat === 'balancing_metode_pembayaran') {
                $isBalancingPembayaran = true;
            }
        } elseif ($saleType === 'tukar_tambah') {
            $tt = $ttData->get($tx->receipt_id);
            $outPrice = $tt ? (float) $tt->sum('outgoing_price') : 0.0;
            if ($outPrice <= 0) {
                $outPrice = $effectivePrice;
            }
            $inPrice = $tt ? (float) $tt->sum('incoming_cost_price') : 0.0;

            $txOmset = $outPrice;
            $txOmsetBersih = $outPrice - $inPrice;
            $isTransaction = true;
        } elseif ($saleType === 'downgrade') {
            $dg = $dgData->get($tx->receipt_id);
            $outDg = $dg ? (float) $dg->sum('outgoing_price') : 0.0;
            $inDg = $dg ? (float) $dg->sum('incoming_cost_price') : 0.0;

            if ($outDg > 0 || $inDg > 0) {
                $txOmset = $outDg;
                $txOmsetBersih = $outDg - $inDg;
            } else {
                $txOmset = 0.0;
                $txOmsetBersih = -$effectivePrice;
            }
            $isTransaction = true;
        } elseif ($saleType === 'refund' || $saleType === 'refund_dp') {
            $txOmset = 0.0;
            $txOmsetBersih = -$effectivePrice;
            $isRefund = true;
            $refundAmt = $effectivePrice;
        } elseif ($saleType === 'angkat_barang') {
            $txOmset = 0.0;
            $txOmsetBersih = -$effectivePrice;
            $isAb = true;
            $abAmt = $effectivePrice;
        }

        return [
            'category' => $cat,
            'sale_type' => $saleType,
            'sales_omset' => $txOmset,
            'omset_bersih' => $txOmsetBersih,
            'is_transaction' => $isTransaction,
            'is_dp' => $isDp,
            'is_pelunasan_dp' => $isPelunasanDp,
            'is_balancing_penjualan' => $isBalancingPenjualan,
            'is_balancing_pembayaran' => $isBalancingPembayaran,
            'is_refund' => $isRefund,
            'is_refund_dp' => $saleType === 'refund_dp',
            'is_ab' => $isAb,
            'refund_amount' => $refundAmt,
            'ab_amount' => $abAmt,
        ];
    }

    /**
     * Ordered hourly axis for TV dashboard (05, 06, ..., 23, 00, ..., 04).
     *
     * @return int[]
     */
    public function orderedHours(): array
    {
        return array_merge(range(5, 23), range(0, 4));
    }
}
