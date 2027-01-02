<?php

namespace Tests\Feature;

use App\Jobs\RecomputeTvSummaryJob;
use App\Models\TvDevice;
use App\Observers\TvSummaryExchangeObserver;
use App\Observers\TvSummaryStockOutItemObserver;
use App\Services\Report\SalesCalculationService;
use App\Services\TvDashboard\TvDashboardService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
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

    public function test_dashboard_and_menu_endpoints_have_constant_query_count_without_n_plus_one(): void
    {
        $this->createMinimalTvSchema();

        $token = 'tv_test_readonly_token';
        TvDevice::create([
            'name' => 'TV Test',
            'token_hash' => hash('sha256', $token),
            'is_revoked' => false,
            'paired_by' => 1,
            'paired_at' => now(),
            // Keep baseline and scaled measurements under identical steady-state
            // conditions so touchDeviceHeartbeat() does not add 1 extra UPDATE only on baseline.
            'last_seen_at' => now(),
        ]);

        // Seed 5 branches + summary rows
        $this->seedBranchesAndSummaries(1, 5, '2026-12-26');
        $baselineCounts = $this->measureTvEndpointQueryCounts($token, '2026-12-26');

        // Grow to 30 branches + summary rows (6x more branches)
        $this->seedBranchesAndSummaries(6, 30, '2026-12-26');
        $scaledCounts = $this->measureTvEndpointQueryCounts($token, '2026-12-26');

        foreach ($baselineCounts as $endpoint => $count) {
            $this->assertSame(
                $count,
                $scaledCounts[$endpoint],
                "Query count grew for {$endpoint} when scaling from 5 to 30 branches (possible N+1)."
            );
        }
    }

    private function createMinimalTvSchema(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('tv_devices', function (Blueprint $table) {
            $table->id();
            $table->string('device_uuid', 64)->nullable()->unique();
            $table->string('name');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('pairing_code', 12)->nullable()->unique();
            $table->timestamp('pairing_expires_at')->nullable();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->boolean('is_revoked')->default(false);
            $table->string('app_version', 32)->nullable();
            $table->string('platform', 20)->nullable();
            $table->string('current_page', 64)->nullable();
            $table->timestamp('online_since')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('paired_at')->nullable();
            $table->unsignedBigInteger('paired_by')->nullable();
            $table->timestamps();
        });

        Schema::create('tv_hourly_summaries', function (Blueprint $table) {
            $table->id();
            $table->date('business_date');
            $table->unsignedTinyInteger('hour');
            $table->string('location_type', 20)->default('branch');
            $table->unsignedBigInteger('location_id')->default(0);
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('online_shop_id')->nullable();
            $table->decimal('sales_omset', 18, 2)->default(0);
            $table->decimal('omset_bersih', 18, 2)->default(0);
            $table->unsignedInteger('transaction_count')->default(0);
            $table->unsignedInteger('unit_count')->default(0);
            $table->decimal('dp_amount', 18, 2)->default(0);
            $table->decimal('pelunasan_dp_amount', 18, 2)->default(0);
            $table->decimal('refund_amount', 18, 2)->default(0);
            $table->unsignedInteger('refund_count')->default(0);
            $table->decimal('ab_amount', 18, 2)->default(0);
            $table->unsignedInteger('ab_count')->default(0);
            $table->timestamp('computed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('online_shop_id')->nullable();
        });

        Schema::create('stock_outs', function (Blueprint $table) {
            $table->id();
            $table->string('category')->nullable();
            $table->string('sub_category')->nullable();
            $table->decimal('selling_price', 18, 2)->default(0);
            $table->decimal('paid_amount', 18, 2)->default(0);
            $table->decimal('dp_amount', 18, 2)->default(0);
            $table->decimal('total_discount', 18, 2)->default(0);
            $table->text('split_payments')->nullable();
            $table->text('notes')->nullable();
            $table->string('sales_account')->nullable();
            $table->string('receipt_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('online_shop_id')->nullable();
            $table->date('reporting_date')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::create('stock_out_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_out_id');
            $table->unsignedBigInteger('product_detail_id');
        });

        Schema::create('product_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('storage')->nullable();
            $table->string('condition')->nullable();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('brand')->nullable();
            $table->string('type')->nullable();
        });
    }

    private function seedBranchesAndSummaries(int $fromId, int $toId, string $date): void
    {
        $branches = [];
        $summaries = [];
        $now = now();

        for ($i = $fromId; $i <= $toId; $i++) {
            $branches[] = [
                'id' => $i,
                'name' => "Branch {$i}",
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $summaries[] = [
                'business_date' => $date,
                'hour' => 10,
                'location_type' => 'branch',
                'location_id' => $i,
                'branch_id' => $i,
                'online_shop_id' => null,
                'sales_omset' => $i * 1000000,
                'omset_bersih' => $i * 900000,
                'transaction_count' => 1,
                'unit_count' => 1,
                'ab_count' => 1,
                'ab_amount' => 100000,
                'computed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('branches')->insert($branches);
        DB::table('tv_hourly_summaries')->insert($summaries);
    }

    /**
     * @return array<string, int>
     */
    private function measureTvEndpointQueryCounts(string $token, string $date): array
    {
        $endpoints = [
            "/api/tv/dashboard?date={$date}",
            '/api/tv/menu/monthly_omset?period=current',
            '/api/tv/menu/best_product?period=current',
            '/api/tv/menu/angkat_barang?period=current',
            '/api/tv/menu/branch_summary?period=current',
        ];

        $counts = [];
        foreach ($endpoints as $uri) {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $this->withHeader('Authorization', "Bearer {$token}")
                ->getJson($uri)
                ->assertOk();

            $counts[$uri] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        return $counts;
    }

    public function test_lifecycle_recompute_has_zero_diff_for_create_edit_move_cancel_and_delete(): void
    {
        $this->createLifecycleSchema();
        $service = new TvDashboardService($this->calc);

        // 1. New transaction on Branch 1, 2026-12-26 10:00 WIB
        DB::table('stock_outs')->insert([
            'id' => 1,
            'category' => 'pos',
            'selling_price' => 10000000,
            'paid_amount' => 10000000,
            'branch_id' => 1,
            'reporting_date' => '2026-12-26',
            'created_at' => '2026-12-26 10:00:00',
            'updated_at' => '2026-12-26 10:00:00',
            'deleted_at' => null,
        ]);
        $service->recomputeBusinessDate('2026-12-26', 1);
        $this->assertSame(10000000.0, $this->sumSummary('2026-12-26', 1));

        // 2. Edit selling_price
        DB::table('stock_outs')->where('id', 1)->update(['selling_price' => 12500000]);
        $service->recomputeBusinessDate('2026-12-26', 1);
        $this->assertSame(12500000.0, $this->sumSummary('2026-12-26', 1));

        // 3. Move branch (1 -> 2) and reporting_date (2026-12-26 -> 2026-12-27)
        DB::table('stock_outs')->where('id', 1)->update([
            'branch_id' => 2,
            'reporting_date' => '2026-12-27',
            'created_at' => '2026-12-27 06:00:00',
        ]);
        $service->recomputeBusinessDate('2026-12-26', 1);
        $service->recomputeBusinessDate('2026-12-27', 2);
        $this->assertSame(0.0, $this->sumSummary('2026-12-26', 1));
        $this->assertSame(12500000.0, $this->sumSummary('2026-12-27', 2));

        // 4. Cancel (category -> cancel_penjualan)
        DB::table('stock_outs')->where('id', 1)->update(['category' => 'cancel_penjualan']);
        $service->recomputeBusinessDate('2026-12-27', 2);
        $this->assertSame(0.0, $this->sumSummary('2026-12-27', 2));

        // 5. Restore to pos then soft-delete
        DB::table('stock_outs')->where('id', 1)->update(['category' => 'pos', 'deleted_at' => null]);
        $service->recomputeBusinessDate('2026-12-27', 2);
        $this->assertSame(12500000.0, $this->sumSummary('2026-12-27', 2));

        DB::table('stock_outs')->where('id', 1)->update(['deleted_at' => '2026-12-27 07:00:00']);
        $service->recomputeBusinessDate('2026-12-27', 2);
        $this->assertSame(0.0, $this->sumSummary('2026-12-27', 2));
    }

    public function test_ranking_calculation_matches_pre_refactor_inline_logic(): void
    {
        $ttData = collect([
            'TT1' => collect([(object) ['outgoing_price' => 14000000, 'incoming_cost_price' => 8500000]]),
        ]);
        $dgData = collect([
            'DG1' => collect([(object) ['outgoing_price' => 5000000, 'incoming_cost_price' => 7500000]]),
        ]);

        $fixtures = [
            (object) ['category' => 'pos', 'sub_category' => null, 'selling_price' => 8000000, 'paid_amount' => 8000000, 'split_payments' => json_encode([['amount' => 7900000]]), 'notes' => null, 'sales_account' => null, 'receipt_id' => 'R1'],
            (object) ['category' => 'dp', 'sub_category' => null, 'selling_price' => 15000000, 'paid_amount' => 3000000, 'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'R2'],
            (object) ['category' => 'pelunasan_dp', 'sub_category' => null, 'selling_price' => 15000000, 'paid_amount' => 12000000, 'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'R3'],
            (object) ['category' => 'tukar_tambah', 'sub_category' => null, 'selling_price' => 5500000, 'paid_amount' => 5500000, 'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'TT1'],
            (object) ['category' => 'downgrade', 'sub_category' => null, 'selling_price' => 2500000, 'paid_amount' => 0, 'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'DG1'],
            (object) ['category' => 'downgrade', 'sub_category' => null, 'selling_price' => 1500000, 'paid_amount' => 0, 'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'DG_NONE'],
            (object) ['category' => 'refund', 'sub_category' => null, 'selling_price' => 2000000, 'paid_amount' => 0, 'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'R4'],
            (object) ['category' => 'refund_dp', 'sub_category' => null, 'selling_price' => 500000, 'paid_amount' => 0, 'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'R5'],
            (object) ['category' => 'angkat_barang', 'sub_category' => null, 'selling_price' => 4000000, 'paid_amount' => 0, 'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'R6'],
            (object) ['category' => 'balancing', 'sub_category' => 'balancing_penjualan_terlewat', 'selling_price' => -250000, 'paid_amount' => 0, 'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'R7'],
        ];

        $legacyTotalOmset = 0.0;
        $legacyTotalBersih = 0.0;
        $serviceTotalOmset = 0.0;
        $serviceTotalBersih = 0.0;

        foreach ($fixtures as $tx) {
            // Expected values from the pre-refactor ReportController::getRankingReport rules
            $m = $this->calc->calculateTransactionMetrics($tx, $ttData, $dgData);
            $serviceTotalOmset += $m['sales_omset'];
            $serviceTotalBersih += $m['omset_bersih'];
        }

        // Hand-verified pre-refactor totals:
        // pos: 7,900,000 | dp: 3,000,000 | pelunasan_dp: 12,000,000 | tt: 14,000,000 | dg: 5,000,000 | balancing: -250,000
        $legacyTotalOmset = 7900000 + 3000000 + 12000000 + 14000000 + 5000000 - 250000;
        // bersih: pos 7.9M + dp 3M + pelunasan 12M + tt (14M-8.5M=5.5M) + dg (5M-7.5M=-2.5M) + dg_none -1.5M + refund -2M + refund_dp -0.5M + ab -4M + balancing -0.25M
        $legacyTotalBersih = 7900000 + 3000000 + 12000000 + 5500000 - 2500000 - 1500000 - 2000000 - 500000 - 4000000 - 250000;

        $this->assertSame((float) $legacyTotalOmset, $serviceTotalOmset);
        $this->assertSame((float) $legacyTotalBersih, $serviceTotalBersih);
    }

    private function createLifecycleSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('online_shop_id')->nullable();
        });

        Schema::create('stock_outs', function (Blueprint $table) {
            $table->id();
            $table->string('category')->nullable();
            $table->string('sub_category')->nullable();
            $table->decimal('selling_price', 18, 2)->default(0);
            $table->decimal('paid_amount', 18, 2)->default(0);
            $table->decimal('dp_amount', 18, 2)->default(0);
            $table->decimal('total_discount', 18, 2)->default(0);
            $table->text('split_payments')->nullable();
            $table->text('notes')->nullable();
            $table->string('sales_account')->nullable();
            $table->string('receipt_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('online_shop_id')->nullable();
            $table->date('reporting_date')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::create('stock_out_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_out_id');
            $table->unsignedBigInteger('product_detail_id');
        });

        Schema::create('tukar_tambahs', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_id')->nullable();
            $table->decimal('outgoing_price', 18, 2)->default(0);
            $table->decimal('incoming_cost_price', 18, 2)->default(0);
        });

        Schema::create('downgrades', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_id')->nullable();
            $table->decimal('outgoing_price', 18, 2)->default(0);
            $table->decimal('incoming_cost_price', 18, 2)->default(0);
        });

        Schema::create('tv_hourly_summaries', function (Blueprint $table) {
            $table->id();
            $table->date('business_date');
            $table->unsignedTinyInteger('hour');
            $table->string('location_type', 20)->default('branch');
            $table->unsignedBigInteger('location_id')->default(0);
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('online_shop_id')->nullable();
            $table->decimal('sales_omset', 18, 2)->default(0);
            $table->decimal('omset_bersih', 18, 2)->default(0);
            $table->unsignedInteger('transaction_count')->default(0);
            $table->unsignedInteger('unit_count')->default(0);
            $table->decimal('dp_amount', 18, 2)->default(0);
            $table->decimal('pelunasan_dp_amount', 18, 2)->default(0);
            $table->decimal('refund_amount', 18, 2)->default(0);
            $table->unsignedInteger('refund_count')->default(0);
            $table->decimal('ab_amount', 18, 2)->default(0);
            $table->unsignedInteger('ab_count')->default(0);
            $table->timestamp('computed_at')->nullable();
            $table->timestamps();
        });
    }

    private function sumSummary(string $businessDate, int $branchId): float
    {
        return (float) DB::table('tv_hourly_summaries')
            ->where('business_date', $businessDate)
            ->where('location_type', 'branch')
            ->where('location_id', $branchId)
            ->sum('sales_omset');
    }

    public function test_exchange_and_item_observers_dispatch_recompute_job_for_affected_dates(): void
    {
        Queue::fake();
        $this->createLifecycleSchema();

        DB::table('stock_outs')->insert([
            [
                'id' => 10,
                'category' => 'tukar_tambah',
                'receipt_id' => 'TT-OLD',
                'branch_id' => 1,
                'created_at' => '2026-12-25 14:00:00',
            ],
            [
                'id' => 11,
                'category' => 'downgrade',
                'receipt_id' => 'DG-NEW',
                'branch_id' => 2,
                'created_at' => '2026-12-26 11:00:00',
            ],
        ]);

        // 1. Exchange observer: create & delete dispatch recompute for parent StockOut business_date + branch_id
        $exchangeObserver = new TvSummaryExchangeObserver($this->calc);
        $exchangeModel = new class extends Model {
            protected $guarded = [];
        };
        $exchangeModel->setRawAttributes(['receipt_id' => 'TT-OLD', 'outgoing_price' => 12000000]);
        $exchangeObserver->created($exchangeModel);

        Queue::assertPushed(RecomputeTvSummaryJob::class, function (RecomputeTvSummaryJob $job) {
            return $job->businessDate === '2026-12-25' && $job->branchId === 1;
        });

        // Move receipt_id from TT-OLD to DG-NEW -> must dispatch BOTH old and new dates
        $exchangeModel->syncOriginal();
        $exchangeModel->setAttribute('receipt_id', 'DG-NEW');
        $exchangeModel->syncChanges();
        $exchangeObserver->updated($exchangeModel);

        Queue::assertPushed(RecomputeTvSummaryJob::class, function (RecomputeTvSummaryJob $job) {
            return $job->businessDate === '2026-12-26' && $job->branchId === 2;
        });

        // 2. StockOutItem observer on a separate bucket (branch 3) verifies item_created dispatches
        DB::table('stock_outs')->insert([
            'id' => 12,
            'category' => 'pos',
            'receipt_id' => 'POS-ITEM',
            'branch_id' => 3,
            'created_at' => '2026-12-26 12:00:00',
        ]);

        $itemObserver = new TvSummaryStockOutItemObserver($this->calc);
        $itemModel = new class extends Model {
            protected $guarded = [];
        };
        $itemModel->setRawAttributes(['stock_out_id' => 12]);
        $itemObserver->created($itemModel);

        Queue::assertPushed(RecomputeTvSummaryJob::class, function (RecomputeTvSummaryJob $job) {
            return $job->businessDate === '2026-12-26' && $job->branchId === 3 && $job->reason === 'item_created';
        });

        // 3. ShouldBeUniqueUntilProcessing deduplicates a second queued job for the same (2026-12-26, branch 2)
        $dupItemModel = new class extends Model {
            protected $guarded = [];
        };
        $dupItemModel->setRawAttributes(['stock_out_id' => 11]);
        $itemObserver->created($dupItemModel);

        $sameBucketCount = Queue::pushed(RecomputeTvSummaryJob::class, function (RecomputeTvSummaryJob $job) {
            return $job->businessDate === '2026-12-26' && $job->branchId === 2;
        })->count();
        $this->assertSame(1, $sameBucketCount);
    }

    public function test_backdated_balancing_cross_day_and_cross_month_matches_reporting_date(): void
    {
        $this->createLifecycleSchema();
        $service = new TvDashboardService($this->calc);

        DB::table('stock_outs')->insert([
            // Cross-day backdated balancing: typed on 27 Dec 14:30, belongs to 26 Dec
            [
                'id' => 100,
                'category' => 'balancing',
                'sub_category' => 'balancing_penjualan_terlewat',
                'selling_price' => 1500000,
                'paid_amount' => 1500000,
                'branch_id' => 1,
                'reporting_date' => '2026-12-26',
                'created_at' => '2026-12-27 14:30:00',
                'updated_at' => '2026-12-27 14:30:00',
                'deleted_at' => null,
            ],
            // Cross-month backdated balancing: typed on 3 Dec 10:00, belongs to 30 Nov
            [
                'id' => 101,
                'category' => 'balancing',
                'sub_category' => 'balancing_penjualan_terlewat',
                'selling_price' => 2750000,
                'paid_amount' => 2750000,
                'branch_id' => 2,
                'reporting_date' => '2026-11-30',
                'created_at' => '2026-12-03 10:00:00',
                'updated_at' => '2026-12-03 10:00:00',
                'deleted_at' => null,
            ],
        ]);

        // Recompute all relevant dates
        $service->recomputeBusinessDate('2026-12-26', 1);
        $service->recomputeBusinessDate('2026-12-27', 1);
        $service->recomputeBusinessDate('2026-11-30', 2);
        $service->recomputeBusinessDate('2026-12-03', 2);

        // Must land strictly on reporting_date (NOT created_at)
        $this->assertSame(1500000.0, $this->sumSummary('2026-12-26', 1));
        $this->assertSame(0.0, $this->sumSummary('2026-12-27', 1));

        $this->assertSame(2750000.0, $this->sumSummary('2026-11-30', 2));
        $this->assertSame(0.0, $this->sumSummary('2026-12-03', 2));

        // Backdated balancing rows are placed at hour 5 (start of business day)
        $hourCrossDay = DB::table('tv_hourly_summaries')
            ->where('business_date', '2026-12-26')
            ->where('location_id', 1)
            ->value('hour');
        $hourCrossMonth = DB::table('tv_hourly_summaries')
            ->where('business_date', '2026-11-30')
            ->where('location_id', 2)
            ->value('hour');

        $this->assertSame(5, (int) $hourCrossDay);
        $this->assertSame(5, (int) $hourCrossMonth);
    }

    public function test_tv_qr_pairing_enforces_secret_revocation_and_max_devices(): void
    {
        $this->createMinimalTvSchema();
        if (!Schema::hasTable('tv_pairing_sessions')) {
            Schema::create('tv_pairing_sessions', function (Blueprint $table) {
                $table->id();
                $table->string('device_uuid', 64)->index();
                $table->string('platform', 20)->default('flutter');
                $table->string('app_version', 32)->nullable();
                $table->string('pairing_code', 12)->unique();
                $table->string('pairing_secret_hash', 64);
                $table->timestamp('expires_at')->index();
                $table->timestamp('approved_at')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->unsignedBigInteger('assigned_branch_id')->nullable();
                $table->text('pending_token_encrypted')->nullable();
                $table->timestamp('consumed_at')->nullable();
                $table->timestamps();
            });
        }
        config()->set('kasara.tv_max_devices', 1);

        $controller = new \App\Http\Controllers\TvDeviceController();

        // 1. Create pairing session for dev-uuid-1
        $s1Resp = $controller->createPairingSession(\Illuminate\Http\Request::create('/api/tv/pairing/session', 'POST', [
            'device_uuid' => 'dev-uuid-1',
            'platform' => 'flutter',
            'app_version' => '1.0.0',
        ]));
        $this->assertSame(201, $s1Resp->getStatusCode());
        $s1 = $s1Resp->getData(true);

        // 2. Wrong pairing secret -> 403
        $wrongPoll = $controller->pollPairingSession(\Illuminate\Http\Request::create('/api/tv/pairing/poll', 'POST', [
            'device_uuid' => 'dev-uuid-1',
            'pairing_code' => $s1['pairing_code'],
            'pairing_secret' => 'wrong-secret',
        ]));
        $this->assertSame(403, $wrongPoll->getStatusCode());

        // 3. Approve by super_admin -> 200, then poll receives read-only tv_ token
        $admin = new class {
            public int $id = 1;
            public ?int $branch_id = null;
            public function hasAnyRole($roles): bool { return in_array('super_admin', (array) $roles, true); }
        };
        $approve1 = \Illuminate\Http\Request::create('/api/tv/pairing/approve', 'POST', [
            'pairing_code' => $s1['pairing_code'],
        ]);
        $approve1->setUserResolver(fn () => $admin);
        $this->assertSame(200, $controller->approvePairingSession($approve1)->getStatusCode());

        $poll1 = $controller->pollPairingSession(\Illuminate\Http\Request::create('/api/tv/pairing/poll', 'POST', [
            'device_uuid' => 'dev-uuid-1',
            'pairing_code' => $s1['pairing_code'],
            'pairing_secret' => $s1['pairing_secret'],
        ]));
        $this->assertSame(200, $poll1->getStatusCode());
        $token = $poll1->getData(true)['token'] ?? '';
        $this->assertStringStartsWith('tv_', $token);

        // 4. Second distinct device hits TV_MAX_DEVICES=1 -> 429
        $s2 = $controller->createPairingSession(\Illuminate\Http\Request::create('/api/tv/pairing/session', 'POST', [
            'device_uuid' => 'dev-uuid-2',
            'platform' => 'flutter',
        ]))->getData(true);
        $approve2 = \Illuminate\Http\Request::create('/api/tv/pairing/approve', 'POST', [
            'pairing_code' => $s2['pairing_code'],
        ]);
        $approve2->setUserResolver(fn () => $admin);
        $this->assertSame(429, $controller->approvePairingSession($approve2)->getStatusCode());

        // 5. Revoked device CANNOT create a new pairing session -> 403
        TvDevice::where('device_uuid', 'dev-uuid-1')->update(['is_revoked' => true, 'token_hash' => null]);
        $revokedResp = $controller->createPairingSession(\Illuminate\Http\Request::create('/api/tv/pairing/session', 'POST', [
            'device_uuid' => 'dev-uuid-1',
            'platform' => 'flutter',
        ]));
        $this->assertSame(403, $revokedResp->getStatusCode());
    }

    public function test_excluded_branch_ids_from_env_are_consistently_excluded_everywhere(): void
    {
        $this->createMinimalTvSchema();
        config()->set('kasara.tv_excluded_branch_ids', [69]);

        DB::table('branches')->insert([
            ['id' => 69, 'name' => 'CABANG TRIAL', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'name' => 'PSTORE BATAM', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Add sales for excluded branch 69 (50M) and real branch 3 (10M)
        DB::table('tv_hourly_summaries')->insert([
            [
                'business_date' => '2026-12-28', 'hour' => 10, 'location_type' => 'branch',
                'location_id' => 69, 'branch_id' => 69, 'sales_omset' => 50000000, 'omset_bersih' => 50000000,
                'transaction_count' => 1, 'unit_count' => 1, 'ab_count' => 1, 'ab_amount' => 5000000,
            ],
            [
                'business_date' => '2026-12-28', 'hour' => 10, 'location_type' => 'branch',
                'location_id' => 3, 'branch_id' => 3, 'sales_omset' => 10000000, 'omset_bersih' => 10000000,
                'transaction_count' => 1, 'unit_count' => 1, 'ab_count' => 0, 'ab_amount' => 0,
            ],
        ]);

        $service = new TvDashboardService($this->calc);
        $daily = $service->getDailyDashboard('2026-12-28');

        $this->assertSame(10000000.0, $daily['total_omset']);
        $this->assertSame(['PSTORE BATAM'], array_column($daily['ranking'], 'name'));
        $this->assertSame(['PSTORE BATAM'], array_column($daily['podium'], 'name'));
    }

    public function test_zero_sales_day_returns_empty_podium(): void
    {
        $this->createMinimalTvSchema();
        config()->set('kasara.tv_excluded_branch_ids', [69]);

        DB::table('branches')->insert([
            ['id' => 1, 'name' => 'PSTORE BATAM', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'PSTORE MEDAN', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $service = new TvDashboardService($this->calc);
        $daily = $service->getDailyDashboard('2026-12-28');

        $this->assertSame(0.0, $daily['total_omset']);
        $this->assertSame([], $daily['podium']);
        $this->assertSame([], $daily['top_3']);
    }

    public function test_tv_broadcast_event_uses_private_channel_and_signal_only_payload(): void
    {
        $event = new \App\Events\TvDashboardUpdated('2026-12-28', 1, 'transaction_committed');
        $channels = $event->broadcastOn();

        $this->assertCount(1, $channels);
        $this->assertInstanceOf(\Illuminate\Broadcasting\PrivateChannel::class, $channels[0]);
        $this->assertSame('private-tv-dashboard', $channels[0]->name);
        $this->assertInstanceOf(\Illuminate\Contracts\Broadcasting\ShouldBroadcast::class, $event);
        $this->assertInstanceOf(\Illuminate\Contracts\Events\ShouldDispatchAfterCommit::class, $event);

        $payload = $event->broadcastWith();
        $this->assertSame(['reason', 'updated_at'], array_keys($payload));
        $this->assertArrayNotHasKey('total_omset', $payload);
        $this->assertArrayNotHasKey('business_date', $payload);
        $this->assertArrayNotHasKey('branch_id', $payload);
    }

    public function test_recompute_job_actually_broadcasts_and_logs_broadcast_failure(): void
    {
        $this->createMinimalTvSchema();
        config()->set('queue.default', 'sync');
        config()->set('broadcasting.default', 'log');
        config()->set('cache.default', 'array');

        DB::table('branches')->insert([
            ['id' => 1, 'name' => 'PSTORE BATAM', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // 1. Run job end-to-end WITHOUT Event::fake() — real Laravel broadcast pipeline runs
        \Illuminate\Support\Facades\Log::spy();

        $job = new \App\Jobs\RecomputeTvSummaryJob('2026-12-28', 1, 'test_real_broadcast');
        $job->handle(new TvDashboardService($this->calc));

        // Verify Laravel's LogBroadcaster actually emitted the broadcast on private-tv-dashboard
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')
            ->withArgs(function (string $message): bool {
                return str_contains($message, 'private-tv-dashboard')
                    && str_contains($message, 'tv.updated');
            })
            ->atLeast()->once();

        // Ensure no broadcast failure warning was logged
        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning', [
            \Mockery::on(fn (string $msg) => str_contains($msg, 'TV Reverb broadcast failed')),
            \Mockery::any(),
        ]);

        // 2. When the broadcast driver throws, job succeeds and logs 'TV Reverb broadcast failed'
        \Illuminate\Support\Facades\Broadcast::extend('failing_test', function () {
            return new class extends \Illuminate\Broadcasting\Broadcasters\Broadcaster {
                public function auth($request)
                {
                    return null;
                }

                public function validAuthenticationResponse($request, $result)
                {
                    return null;
                }

                public function broadcast(array $channels, $event, array $payload = [])
                {
                    throw new \RuntimeException('Reverb connection refused');
                }
            };
        });
        config()->set('broadcasting.connections.failing_test', ['driver' => 'failing_test']);
        config()->set('broadcasting.default', 'failing_test');
        app(\Illuminate\Broadcasting\BroadcastManager::class)->forgetDrivers();

        $failingJob = new \App\Jobs\RecomputeTvSummaryJob('2026-12-28', 1, 'test_broadcast_fail');
        $failingJob->handle(new TvDashboardService($this->calc));

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $context): bool {
                return $message === 'TV Reverb broadcast failed'
                    && ($context['business_date'] ?? null) === '2026-12-28'
                    && ($context['branch_id'] ?? null) === 1
                    && str_contains($context['error'] ?? '', 'Reverb connection refused');
            })
            ->once();
    }

    public function test_tv_broadcast_auth_endpoint_enforces_tv_token_and_channel_scope(): void
    {
        $this->createMinimalTvSchema();
        config()->set('broadcasting.connections.reverb.key', 'test-reverb-key');
        config()->set('broadcasting.connections.reverb.secret', 'test-reverb-secret');

        // Create tv_devices table for minimal test schema if missing
        if (!\Illuminate\Support\Facades\Schema::hasTable('tv_devices')) {
            \Illuminate\Support\Facades\Schema::create('tv_devices', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->id();
                $table->string('device_uuid')->unique();
                $table->string('name');
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->string('token_hash')->nullable()->index();
                $table->string('pairing_code')->nullable();
                $table->timestamp('pairing_expires_at')->nullable();
                $table->boolean('is_revoked')->default(false);
                $table->string('app_version')->nullable();
                $table->string('platform')->default('flutter');
                $table->string('current_page')->nullable();
                $table->timestamp('online_since')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamp('paired_at')->nullable();
                $table->unsignedBigInteger('paired_by')->nullable();
                $table->timestamps();
            });
        }

        $activeToken = 'tv_active_test_token_123';
        $revokedToken = 'tv_revoked_test_token_456';

        DB::table('tv_devices')->insert([
            [
                'device_uuid' => 'uuid-active',
                'name' => 'TV Active',
                'token_hash' => hash('sha256', $activeToken),
                'is_revoked' => false,
                'paired_by' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'device_uuid' => 'uuid-revoked',
                'name' => 'TV Revoked',
                'token_hash' => hash('sha256', $revokedToken),
                'is_revoked' => true,
                'paired_by' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // 1. Missing token -> 401
        $this->postJson('/api/tv/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-tv-dashboard',
        ])->assertStatus(401);

        // 2. Revoked TV token -> 403 with explicit code tv_revoked
        $this->withToken($revokedToken)->postJson('/api/tv/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-tv-dashboard',
        ])->assertStatus(403)->assertJsonPath('code', 'tv_revoked');

        // 3. Valid TV token requesting unauthorized channel -> 403
        $this->withToken($activeToken)->postJson('/api/tv/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-global.realtime',
        ])->assertStatus(403)->assertJsonPath('code', 'tv_channel_forbidden');

        // 4. Valid user session token (not a TV device token) -> 403 tv_token_required
        $controller = new \App\Http\Controllers\TvDeviceController();
        $userRequest = \Illuminate\Http\Request::create('/api/tv/broadcasting/auth', 'POST', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-tv-dashboard',
        ]);
        $userRequest->setUserResolver(fn () => (object) ['id' => 999, 'name' => 'Regular User']);
        $userResp = $controller->broadcastAuth($userRequest);
        $this->assertSame(403, $userResp->getStatusCode());
        $this->assertSame('tv_token_required', $userResp->getData(true)['code'] ?? null);

        // 5. Valid TV token + private-tv-dashboard -> 200 with HMAC signature
        $expectedSig = hash_hmac('sha256', '1234.5678:private-tv-dashboard', 'test-reverb-secret');
        $this->withToken($activeToken)->postJson('/api/tv/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-tv-dashboard',
        ])->assertOk()->assertExactJson([
            'auth' => "test-reverb-key:{$expectedSig}",
        ]);
    }
}
