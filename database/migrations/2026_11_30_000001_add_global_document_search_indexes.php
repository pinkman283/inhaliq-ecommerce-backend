<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index('tracking_code', 'orders_tracking_code_index');
            $table->index('customer_phone', 'orders_customer_phone_index');
            $table->index('payment_transaction_id', 'orders_payment_transaction_id_index');
        });

        Schema::table('customer_payments', function (Blueprint $table) {
            $table->index('reference_number', 'customer_payments_reference_number_index');
        });

        Schema::table('order_returns', function (Blueprint $table) {
            $table->index('courier_tracking_code', 'order_returns_courier_tracking_code_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_tracking_code_index');
            $table->dropIndex('orders_customer_phone_index');
            $table->dropIndex('orders_payment_transaction_id_index');
        });

        Schema::table('customer_payments', function (Blueprint $table) {
            $table->dropIndex('customer_payments_reference_number_index');
        });

        Schema::table('order_returns', function (Blueprint $table) {
            $table->dropIndex('order_returns_courier_tracking_code_index');
        });
    }
};
