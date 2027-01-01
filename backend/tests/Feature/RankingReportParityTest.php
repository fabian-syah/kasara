<?php

namespace Tests\Feature;

use App\Http\Controllers\ReportController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RankingReportParityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('stock_out_items');
        Schema::dropIfExists('product_details');
        Schema::dropIfExists('products');
        Schema::dropIfExists('downgrades');
        Schema::dropIfExists('tukar_tambahs');
        Schema::dropIfExists('stock_outs');
        Schema::dropIfExists('users');
        Schema::dropIfExists('online_shops');
        Schema::dropIfExists('branches');

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('online_shops', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('online_shop_id')->nullable();
            $table->timestamps();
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

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('brand')->nullable();
            $table->string('type')->nullable();
        });

        Schema::create('product_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
        });

        Schema::create('stock_out_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_out_id');
            $table->unsignedBigInteger('product_detail_id');
        });
    }

    private function makeSuperAdminStub(): object
    {
        return new class {
            public function hasRole($roles): bool
            {
                $list = is_array($roles) ? $roles : [$roles];
                return in_array('super_admin', $list, true);
            }

            public function getAccessibleBranchIds(): array
            {
                return [];
            }

            public function getAccessibleOnlineShopIds(): array
            {
                return [];
            }
        };
    }

    public function test_ranking_report_matches_all_scenarios_including_balancing_tt_dg_refund_and_online(): void
    {
        DB::table('branches')->insert([
            ['id' => 1, 'name' => 'PSTORE BATAM', 'is_active' => true],
        ]);
        DB::table('online_shops')->insert([
            ['id' => 10, 'name' => 'SHOPEE OFFICIAL', 'is_active' => true],
        ]);
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'CS Batam', 'branch_id' => 1, 'online_shop_id' => null],
            ['id' => 2, 'name' => 'CS Shopee', 'branch_id' => null, 'online_shop_id' => 10],
        ]);

        // Seed diverse transactions for 2026-12-20 (plus backdated balancing created on 2026-12-27)
        DB::table('stock_outs')->insert([
            // Regular sale with split_payments capped at selling_price (change = 500k)
            [
                'id' => 1, 'category' => 'pos', 'sub_category' => null,
                'selling_price' => 10000000, 'paid_amount' => 10000000,
                'split_payments' => json_encode([['amount' => 6000000], ['amount' => 4500000]]),
                'notes' => null, 'sales_account' => null, 'receipt_id' => 'R-SALE-1',
                'user_id' => 1, 'branch_id' => 1, 'online_shop_id' => null,
                'reporting_date' => '2026-12-20', 'created_at' => '2026-12-20 10:00:00',
            ],
            // Backdated balancing mundur (created 7 days later, reported on 2026-12-20)
            [
                'id' => 2, 'category' => 'balancing', 'sub_category' => 'balancing_penjualan_terlewat',
                'selling_price' => 2500000, 'paid_amount' => 2500000,
                'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'R-BAL-1',
                'user_id' => 1, 'branch_id' => 1, 'online_shop_id' => null,
                'reporting_date' => '2026-12-20', 'created_at' => '2026-12-27 14:00:00',
            ],
            // Tukar tambah
            [
                'id' => 3, 'category' => 'tukar_tambah', 'sub_category' => null,
                'selling_price' => 5000000, 'paid_amount' => 5000000,
                'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'R-TT-1',
                'user_id' => 1, 'branch_id' => 1, 'online_shop_id' => null,
                'reporting_date' => '2026-12-20', 'created_at' => '2026-12-20 12:00:00',
            ],
            // Downgrade with downgrades row
            [
                'id' => 4, 'category' => 'downgrade', 'sub_category' => null,
                'selling_price' => 2000000, 'paid_amount' => 0,
                'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'R-DG-1',
                'user_id' => 1, 'branch_id' => 1, 'online_shop_id' => null,
                'reporting_date' => '2026-12-20', 'created_at' => '2026-12-20 13:00:00',
            ],
            // Refund
            [
                'id' => 5, 'category' => 'refund', 'sub_category' => null,
                'selling_price' => 3000000, 'paid_amount' => 0,
                'split_payments' => null, 'notes' => null, 'sales_account' => null, 'receipt_id' => 'R-REF-1',
                'user_id' => 1, 'branch_id' => 1, 'online_shop_id' => null,
                'reporting_date' => '2026-12-20', 'created_at' => '2026-12-20 15:00:00',
            ],
            // Online shop sale (resolved via user.online_shop_id when stock_outs.online_shop_id is null)
            [
                'id' => 6, 'category' => 'shopee', 'sub_category' => null,
                'selling_price' => 8000000, 'paid_amount' => 8000000,
                'split_payments' => json_encode([['amount' => 7500000]]),
                'notes' => null, 'sales_account' => null, 'receipt_id' => 'R-ONL-1',
                'user_id' => 2, 'branch_id' => null, 'online_shop_id' => null,
                'reporting_date' => '2026-12-20', 'created_at' => '2026-12-20 16:00:00',
            ],
        ]);

        DB::table('tukar_tambahs')->insert([
            'receipt_id' => 'R-TT-1',
            'outgoing_price' => 12000000,
            'incoming_cost_price' => 7000000,
        ]);

        DB::table('downgrades')->insert([
            'receipt_id' => 'R-DG-1',
            'outgoing_price' => 6000000,
            'incoming_cost_price' => 8000000,
        ]);

        $request = Request::create('/api/reports/ranking', 'GET', [
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-20',
        ]);
        $request->setUserResolver(fn () => $this->makeSuperAdminStub());

        $controller = new ReportController();
        $data = $controller->getRankingReport($request)->getData(true);

        $this->assertCount(2, $data);

        // Offline branch:
        // sales_omset = 10,000,000 (sale capped) + 2,500,000 (balancing) + 12,000,000 (TT out) + 6,000,000 (DG out) = 30,500,000
        // omset_bersih = 10,000,000 + 2,500,000 + (12,000,000 - 7,000,000) + (6,000,000 - 8,000,000) - 3,000,000 (refund) = 12,500,000
        $offline = $data[0];
        $this->assertSame('Offline', $offline['type']);
        $this->assertSame('PSTORE BATAM', $offline['name']);
        $this->assertSame(30500000.0, (float) $offline['omset']);
        $this->assertSame(12500000.0, (float) $offline['omset_bersih']);
        $this->assertSame(2500000.0, (float) $offline['balancing_penjualan_amount']);
        $this->assertSame(4, $offline['transaction_count']);
        $this->assertSame(1, $offline['refund_count']);
        $this->assertSame(3000000.0, (float) $offline['refund_amount']);

        // Online shop:
        // sales_omset = 7,500,000 (capped by split_payments)
        $online = $data[1];
        $this->assertSame('Online', $online['type']);
        $this->assertSame('SHOPEE OFFICIAL', $online['name']);
        $this->assertSame(7500000.0, (float) $online['omset']);
        $this->assertSame(7500000.0, (float) $online['omset_bersih']);
        $this->assertSame(1, $online['transaction_count']);
    }
}
