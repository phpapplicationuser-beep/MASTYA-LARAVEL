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
        Schema::create('web_settings', function (Blueprint $table) {
            $table->id();

            // Website Details
            $table->string('site_name')->nullable();
            $table->string('site_logo')->nullable();
            $table->string('site_favicon')->nullable();

            $table->string('support_email')->nullable();
            $table->string('support_phone')->nullable();

            $table->text('address')->nullable();

            // Delivery Settings
            $table->decimal('minimum_order_amount', 10, 2)->default(0);
            $table->decimal('delivery_charge', 10, 2)->default(0);
            $table->decimal('free_delivery_above', 10, 2)->default(0);

            // Tax
            $table->decimal('tax_percentage', 5, 2)->default(0);

            // Razorpay
            $table->string('razorpay_key')->nullable();
            $table->string('razorpay_secret')->nullable();

            // Firebase
            $table->text('google_map_api_key')->nullable();

            $table->longText('terms_conditions')->nullable();

            $table->longText('privacy_policy')->nullable();

            $table->longText('return_refund_policy')->nullable();

            $table->string('instagram_url', 500)->nullable();

            $table->string('facebook_url', 500)->nullable();

            $table->string('youtube_url', 500)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('web_settings');
    }
};
