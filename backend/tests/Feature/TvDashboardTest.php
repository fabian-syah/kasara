<?php

namespace Tests\Feature;

use App\Models\TvDevice;
use App\Services\Report\SalesCalculationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
            'paired_at' => now(),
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
            $table->string('name');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('pairing_code', 12)->nullable()->unique();
            $table->timestamp('pairing_expires_at')->nullable();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->boolean('is_revoked')->default(false);
            $table->string('app_version', 32)->nullable();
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

        Schema::create('stock_outs', function (Blueprint $table) {
            $table->id();
            $table->string('category')->nullable();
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
}
