<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {

            $table->id();

            $table->foreignId('order_id')->constrained()->cascadeOnDelete();

            $table->foreignId('product_id')->constrained()->cascadeOnDelete();

            $table->foreignId('weight_variant_id')
                ->nullable()
                ->constrained('product_variants')
                ->nullOnDelete();

            $table->foreignId('cutting_style_id')
                ->nullable()
                ->constrained('cutting_styles')
                ->nullOnDelete();

            $table->string('product_name');

            $table->string('variant_name')->nullable();

            $table->string('weight_label')->nullable();

            $table->string('cutting_style_name')->nullable();

            $table->decimal('price', 10, 2);

            $table->integer('quantity');

            $table->decimal('total', 10, 2);

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
