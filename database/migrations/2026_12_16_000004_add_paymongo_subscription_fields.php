<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_subscriptions', function (Blueprint $table) {
            $table->string('paymongo_customer_id')->nullable()->unique();
            $table->string('paymongo_subscription_id')->nullable()->unique();
            $table->string('paymongo_mode', 12)->nullable();
            $table->timestamp('payment_verified_at')->nullable();
            $table->string('cancellation_reason')->nullable();
            $table->text('cancellation_details')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->foreignId('canceled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('company_subscriptions', function (Blueprint $table) {
            $table->dropUnique(['paymongo_customer_id']);
            $table->dropUnique(['paymongo_subscription_id']);
            $table->dropColumn([
                'paymongo_customer_id', 'paymongo_subscription_id', 'paymongo_mode',
                'payment_verified_at', 'cancellation_reason', 'cancellation_details', 'canceled_at',
            ]);
            $table->dropConstrainedForeignId('canceled_by_user_id');
        });
    }
};
