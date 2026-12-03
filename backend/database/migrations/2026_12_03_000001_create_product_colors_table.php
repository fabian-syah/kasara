<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('product_colors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_type_id')->constrained('product_types')->onDelete('cascade');
            $table->string('condition', 30)->default('new');
            $table->string('ram', 50)->nullable();
            $table->string('storage', 50)->nullable();
            $table->string('color', 100);
            $table->timestamps();

            $table->index(['product_type_id', 'condition', 'ram', 'storage'], 'colors_type_cond_cap_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_colors');
    }
};
