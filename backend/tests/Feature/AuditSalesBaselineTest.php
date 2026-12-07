<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductDetail;
use App\Models\StockOut;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditSalesBaselineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleAndUserSeeder::class);
    }

    public function test_audit_sales_lite_2026_12_07_matches_baseline_structure_and_totals(): void
    {
        $branch = Branch::create([
            'code' => 'PST-TEST01',
            'name' => 'Cabang Test 01',
            'timezone' => 'WIB',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'branch_id' => $branch->id,
            'username' => 'audit_tester',
        ]);
        $user->assignRole('super_admin');

        $paymentMethod = PaymentMethod::create([
            'name' => 'CASH',
            'category' => 'cash',
            'is_active' => true,
        ]);

        $hpProduct = Product::create([
            'name' => 'iPhone 15 Pro',
            'sku' => 'IP15P-TEST',
            'price' => 15000000,
            'brand' => 'Apple',
            'is_active' => true,
        ]);

        $nonHpProduct = Product::create([
            'name' => 'Case Clear MagSafe',
            'sku' => 'CASE-TEST',
            'price' => 150000,
            'brand' => 'Generic',
            'is_active' => true,
        ]);

        $unit1 = ProductDetail::create([
            'product_id' => $hpProduct->id,
            'imei' => '351111111111111',
            'storage' => '256GB',
            'condition' => 'new',
            'status' => 'sold',
            'placement_type' => 'branch',
            'placement_id' => $branch->id,
            'cost_price' => 13000000,
            'selling_price' => 15000000,
        ]);

        $stockOutHp = StockOut::create([
            'receipt_id' => 'O07DEC-TST1',
            'category' => 'penjualan_store',
            'selling_price' => 15000000,
            'paid_amount' => 15000000,
            'payment_method_id' => $paymentMethod->id,
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'reporting_date' => '2026-12-07',
            'customer_name' => 'Budi',
            'customer_wa' => '081234567890',
        ]);

        DB::table('stock_out_items')->insert([
            'stock_out_id' => $stockOutHp->id,
            'product_detail_id' => $unit1->id,
            'selling_price' => 15000000,
            'item_discount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $stockOutNhp = StockOut::create([
            'receipt_id' => 'O07DEC-TST2',
            'category' => 'penjualan_store',
            'selling_price' => 300000,
            'paid_amount' => 300000,
            'payment_method_id' => $paymentMethod->id,
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'reporting_date' => '2026-12-07',
            'customer_name' => 'Siti',
            'customer_wa' => '081298765432',
        ]);

        DB::table('stock_out_non_hp_items')->insert([
            'stock_out_id' => $stockOutNhp->id,
            'product_id' => $nonHpProduct->id,
            'quantity' => 2,
            'selling_price' => 150000,
            'item_discount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($user)->getJson('/api/audit/sales?start_date=2026-12-07&end_date=2026-12-07&page=1&lite=1');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'daily_sales' => ['data', 'current_page', 'last_page', 'per_page', 'total'],
                'brand_sales',
                'type_sales',
                'condition_sales',
                'distributor_sales',
                'cs_sales',
                'daily_history',
                'report_summary' => [
                    'audit_stats' => ['sudah_diaudit', 'belum_diaudit', 'total_cancel', 'total_transaksi'],
                    'payments',
                    'payment_total',
                    'omset_bersih',
                    'dist_map',
                    'dist_map_rp',
                    'stock_report',
                    'stock_details',
                    'sold_details',
                    'activities',
                    'debug' => ['total_hp_items', 'total_nhp_items'],
                ],
                'filter_options' => ['products', 'distributors'],
            ]);

        $payload = $response->json();

        $this->assertSame(2, $payload['daily_sales']['total']);
        $this->assertCount(2, $payload['daily_sales']['data']);
        $this->assertEquals(15300000, $payload['report_summary']['payment_total']);
        $this->assertEquals(15300000, $payload['report_summary']['omset_bersih']);
        $this->assertSame(1, $payload['report_summary']['dist_map']['iphone']);
        $this->assertSame(2, $payload['report_summary']['dist_map']['others']);
        $this->assertSame(1, $payload['report_summary']['debug']['total_hp_items']);
        $this->assertSame(2, $payload['report_summary']['debug']['total_nhp_items']);
        $this->assertSame(2, $payload['report_summary']['audit_stats']['total_transaksi']);
        $this->assertSame(2, $payload['report_summary']['audit_stats']['belum_diaudit']);
        $this->assertSame(0, $payload['report_summary']['audit_stats']['sudah_diaudit']);
    }
}
