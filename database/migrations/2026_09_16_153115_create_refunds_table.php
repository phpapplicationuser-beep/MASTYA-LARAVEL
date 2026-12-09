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
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();

            $table->foreignId('order_id')
                ->constrained('orders')
                ->cascadeOnDelete();

            $table->foreignId('payment_id')
                ->nullable()
                ->constrained('payments')
                ->nullOnDelete();

            $table->enum('refund_method', [
                'razorpay',
                'cash',
                'upi',
                'card',
                'bank_transfer',
                'other'
            ]);

            $table->decimal('amount', 12, 2);

            $table->enum('status', [
                'pending',
                'processed',
                'failed'
            ])->default('pending');

            $table->string('gateway_refund_id')->nullable();

            $table->string('transaction_id')->nullable();

            $table->text('note')->nullable();

            $table->json('gateway_response')->nullable();

            $table->timestamp('refunded_at')->nullable();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('admins')
                ->nullOnDelete();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
