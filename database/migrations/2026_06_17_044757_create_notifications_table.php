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
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();

            // Receiver Type
            $table->enum('receiver_type', [
                'admin',
                'customer',
                'vendor',
                'driver'
            ]);

            // Notification Type
            $table->enum('type', [
                'callback_request',
                'complaint_created',
                'complaint_updated',
                'order_created',
                'order_assigned',
                'order_delivered',
                'payment_received',
                'general'
            ]);

            $table->string('title');

            $table->text('message');

            // Related Record
            $table->unsignedBigInteger('reference_id')->nullable();

            $table->string('reference_type')->nullable();

            // Firebase Push Sent
            $table->boolean('push_sent')->default(false);

            // Read Status
            $table->timestamp('read_at')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
