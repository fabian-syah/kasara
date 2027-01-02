<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tv_hourly_summaries', function (Blueprint $table) {
            $table->id();
            $table->date('business_date');
            $table->unsignedTinyInteger('hour'); // 0..23 in Asia/Jakarta (WIB)
            $table->string('location_type', 20)->default('branch'); // 'branch' or 'online_shop'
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

            $table->unique(
                ['business_date', 'hour', 'location_type', 'location_id'],
                'tv_hourly_summaries_unique_bucket'
            );
            $table->index(['business_date', 'location_type'], 'tv_hourly_summaries_date_type_idx');
            $table->index(['business_date', 'hour'], 'tv_hourly_summaries_date_hour_idx');
            $table->index(['branch_id', 'business_date'], 'tv_hourly_summaries_branch_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tv_hourly_summaries');
    }
};
