<?php

namespace Tests\Feature;

use App\Services\Report\SalesCalculationService;
use Tests\TestCase;

class TvDashboardTest extends TestCase
{
    private SalesCalculationService $calc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calc = new SalesCalculationService();
    }

    public function test_business_date_cutoff_at_0459_and_0500_wib(): void
    {
        $beforeCutoff = '2026-12-12 04:59:59';
        $atCutoff = '2026-12-12 05:00:00';

        $this->assertSame('2026-12-11', $this->calc->resolveBusinessDate($beforeCutoff));
        $this->assertSame('2026-12-12', $this->calc->resolveBusinessDate($atCutoff));
    }

    public function test_wita_timestamp_uses_wib_0500_boundary(): void
    {
        // 05:30 WITA == 04:30 WIB -> still belongs to previous WIB business date
        $this->assertSame('2026-12-11', $this->calc->resolveBusinessDate('2026-12-12 05:30:00+08:00'));
        // 06:00 WITA == 05:00 WIB -> belongs to new WIB business date
        $this->assertSame('2026-12-12', $this->calc->resolveBusinessDate('2026-12-12 06:00:00+08:00'));
    }

    public function test_ordered_hours_starts_at_05_and_ends_at_04(): void
    {
        $hours = $this->calc->orderedHours();

        $this->assertCount(24, $hours);
        $this->assertSame(5, $hours[0]);
        $this->assertSame(4, $hours[23]);
    }

    public function test_shared_calculation_matches_ranking_report_rules(): void
    {
        $empty = collect();

        // 1. Regular sale capped by split_payments
        $sale = (object) [
            'category' => 'pos',
            'sub_category' => null,
            'selling_price' => 10000000,
            'paid_amount' => 10000000,
            'split_payments' => json_encode([['amount' => 9500000]]),
            'notes' => null,
            'sales_account' => null,
            'receipt_id' => 'R1',
        ];
        $m = $this->calc->calculateTransactionMetrics($sale, $empty, $empty);
        $this->assertSame(9500000.0, $m['sales_omset']);
        $this->assertSame(9500000.0, $m['omset_bersih']);

        // 2. DP uses paid_amount
        $dp = (object) [
            'category' => 'dp',
            'sub_category' => null,
            'selling_price' => 15000000,
            'paid_amount' => 2000000,
            'split_payments' => null,
            'notes' => null,
            'sales_account' => null,
            'receipt_id' => 'R2',
        ];
        $mDp = $this->calc->calculateTransactionMetrics($dp, $empty, $empty);
        $this->assertSame(2000000.0, $mDp['sales_omset']);
        $this->assertTrue($mDp['is_dp']);

        // 3. Refund does not reduce sales_omset, reduces omset_bersih
        $refund = (object) [
            'category' => 'refund',
            'sub_category' => null,
            'selling_price' => 3000000,
            'paid_amount' => 0,
            'split_payments' => null,
            'notes' => null,
            'sales_account' => null,
            'receipt_id' => 'R3',
        ];
        $mRef = $this->calc->calculateTransactionMetrics($refund, $empty, $empty);
        $this->assertSame(0.0, $mRef['sales_omset']);
        $this->assertSame(-3000000.0, $mRef['omset_bersih']);
        $this->assertTrue($mRef['is_refund']);

        // 4. Tukar tambah uses outgoing_price for sales_omset and net diff for omset_bersih
        $tt = (object) [
            'category' => 'tukar_tambah',
            'sub_category' => null,
            'selling_price' => 5000000,
            'paid_amount' => 5000000,
            'split_payments' => null,
            'notes' => null,
            'sales_account' => null,
            'receipt_id' => 'TT1',
        ];
        $ttData = collect([
            'TT1' => collect([(object) ['outgoing_price' => 12000000, 'incoming_cost_price' => 7000000]]),
        ]);
        $mTt = $this->calc->calculateTransactionMetrics($tt, $ttData, $empty);
        $this->assertSame(12000000.0, $mTt['sales_omset']);
        $this->assertSame(5000000.0, $mTt['omset_bersih']);

        // 5. Downgrade with record uses outgoing_price and net diff
        $dg = (object) [
            'category' => 'downgrade',
            'sub_category' => null,
            'selling_price' => 2000000,
            'paid_amount' => 0,
            'split_payments' => null,
            'notes' => null,
            'sales_account' => null,
            'receipt_id' => 'DG1',
        ];
        $dgData = collect([
            'DG1' => collect([(object) ['outgoing_price' => 4000000, 'incoming_cost_price' => 6000000]]),
        ]);
        $mDg = $this->calc->calculateTransactionMetrics($dg, $empty, $dgData);
        $this->assertSame(4000000.0, $mDg['sales_omset']);
        $this->assertSame(-2000000.0, $mDg['omset_bersih']);

        // 6. Cancel penjualan is skipped (returns null)
        $cancel = (object) [
            'category' => 'cancel_penjualan',
            'sub_category' => null,
            'selling_price' => 5000000,
            'paid_amount' => 0,
            'split_payments' => null,
            'notes' => null,
            'sales_account' => null,
            'receipt_id' => 'C1',
        ];
        $this->assertNull($this->calc->calculateTransactionMetrics($cancel, $empty, $empty));
    }
}
