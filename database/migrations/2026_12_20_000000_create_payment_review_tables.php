<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('payer_name', 160);
            $table->string('payer_email');
            $table->string('billing_interval', 12);
            $table->unsignedInteger('amount');
            $table->string('proof_mime', 40);
            $table->longText('proof_base64');
            $table->string('status', 20)->default('pending')->index();
            $table->text('review_reason')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('company_subscriptions', function (Blueprint $table) {
            $table->foreignId('manual_payment_submission_id')->nullable()
                ->constrained('payment_submissions')->nullOnDelete();
            $table->timestamp('desktop_verified_at')->nullable();
        });

        Schema::create('admin_push_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 512)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_push_devices');
        Schema::table('company_subscriptions', function (Blueprint $table) {
            $table->dropColumn('desktop_verified_at');
            $table->dropConstrainedForeignId('manual_payment_submission_id');
        });
        Schema::dropIfExists('payment_submissions');
    }
};
