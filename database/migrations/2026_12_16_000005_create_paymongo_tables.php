<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paymongo_plans', function (Blueprint $table) {
            $table->id();
            $table->string('mode', 12);
            $table->string('billing_interval', 12);
            $table->string('provider_plan_id')->unique();
            $table->unsignedInteger('amount');
            $table->timestamps();
            $table->unique(['mode', 'billing_interval']);
        });

        Schema::create('paymongo_checkout_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('mode', 12);
            $table->string('billing_interval', 12);
            $table->unsignedInteger('amount');
            $table->string('provider_customer_id')->nullable();
            $table->string('provider_subscription_id')->nullable()->unique();
            $table->string('payment_intent_id')->nullable();
            $table->string('status', 24)->default('pending');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('paymongo_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider_event_id')->unique();
            $table->string('event_type', 120);
            $table->string('mode', 12);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paymongo_webhook_events');
        Schema::dropIfExists('paymongo_checkout_attempts');
        Schema::dropIfExists('paymongo_plans');
    }
};
