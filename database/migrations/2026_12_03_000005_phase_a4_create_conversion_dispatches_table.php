<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persistent server-side conversion dispatch ledger enforcing idempotency,
     * failure recovery, and privacy-safe diagnostics across GA4 MP and Meta CAPI.
     */
    public function up(): void
    {
        Schema::create('conversion_dispatches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('refund_adjustment_id')->nullable()->constrained('refund_adjustments')->nullOnDelete();
            $table->unsignedBigInteger('order_return_id')->nullable()->index();
            $table->string('provider', 32); // ga4_mp | meta_capi
            $table->string('event_name', 64); // purchase | refund | order_placed | order_cancelled | delivery_failed
            $table->string('idempotency_key', 120)->unique();
            $table->string('event_id', 120)->nullable()->index();
            $table->string('transaction_id', 80)->nullable()->index();
            $table->string('currency', 10)->default('BDT');
            $table->decimal('value', 12, 2)->default(0.00);
            $table->string('status', 32)->default('pending')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('last_error')->nullable();
            $table->json('request_payload')->nullable();
            $table->text('response_excerpt')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('next_retry_at')->nullable()->index();
            $table->timestamps();

            $table->index(['order_id', 'provider', 'event_name'], 'idx_conv_order_provider_event');
            $table->index(['status', 'next_retry_at'], 'idx_conv_status_retry');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversion_dispatches');
    }
};
