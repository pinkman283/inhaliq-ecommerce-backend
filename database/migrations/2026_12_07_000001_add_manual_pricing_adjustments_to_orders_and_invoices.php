<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'promo_discount_amount')) {
                $table->decimal('promo_discount_amount', 12, 2)->default(0.00)->after('discount_amount');
            }
            if (!Schema::hasColumn('orders', 'manual_discount_amount')) {
                $table->decimal('manual_discount_amount', 12, 2)->default(0.00)->after('promo_discount_amount');
            }
            if (!Schema::hasColumn('orders', 'order_manual_discount')) {
                $table->json('order_manual_discount')->nullable()->after('manual_discount_amount');
            }
            if (!Schema::hasColumn('orders', 'additional_charges')) {
                $table->json('additional_charges')->nullable()->after('order_manual_discount');
            }
            if (!Schema::hasColumn('orders', 'additional_charges_total')) {
                $table->decimal('additional_charges_total', 12, 2)->default(0.00)->after('additional_charges');
            }
        });

        Schema::table('order_items', function (Blueprint $table) {
            if (!Schema::hasColumn('order_items', 'promo_discount_amount')) {
                $table->decimal('promo_discount_amount', 12, 2)->default(0.00)->after('discount_amount');
            }
            if (!Schema::hasColumn('order_items', 'manual_discount_type')) {
                $table->string('manual_discount_type', 16)->nullable()->after('promo_discount_amount');
            }
            if (!Schema::hasColumn('order_items', 'manual_discount_value')) {
                $table->decimal('manual_discount_value', 12, 2)->nullable()->after('manual_discount_type');
            }
            if (!Schema::hasColumn('order_items', 'manual_discount_amount')) {
                $table->decimal('manual_discount_amount', 12, 2)->default(0.00)->after('manual_discount_value');
            }
            if (!Schema::hasColumn('order_items', 'manual_discount_reason')) {
                $table->string('manual_discount_reason', 500)->nullable()->after('manual_discount_amount');
            }
            if (!Schema::hasColumn('order_items', 'order_manual_discount_amount')) {
                $table->decimal('order_manual_discount_amount', 12, 2)->default(0.00)->after('manual_discount_reason');
            }
        });

        Schema::table('order_amendments', function (Blueprint $table) {
            if (!Schema::hasColumn('order_amendments', 'additional_charges_delta')) {
                $table->decimal('additional_charges_delta', 12, 2)->default(0.00)->after('discount_delta');
            }
        });

        Schema::table('sales_invoices', function (Blueprint $table) {
            if (!Schema::hasColumn('sales_invoices', 'promo_discount_amount')) {
                $table->decimal('promo_discount_amount', 12, 2)->default(0.00)->after('discount_amount');
            }
            if (!Schema::hasColumn('sales_invoices', 'manual_discount_amount')) {
                $table->decimal('manual_discount_amount', 12, 2)->default(0.00)->after('promo_discount_amount');
            }
            if (!Schema::hasColumn('sales_invoices', 'additional_charges_total')) {
                $table->decimal('additional_charges_total', 12, 2)->default(0.00)->after('tax_amount');
            }
            if (!Schema::hasColumn('sales_invoices', 'pricing_breakdown')) {
                $table->json('pricing_breakdown')->nullable()->after('metadata');
            }
        });

        Schema::table('sales_invoice_items', function (Blueprint $table) {
            if (!Schema::hasColumn('sales_invoice_items', 'original_unit_price')) {
                $table->decimal('original_unit_price', 14, 2)->nullable()->after('unit_price');
            }
            if (!Schema::hasColumn('sales_invoice_items', 'is_price_overridden')) {
                $table->boolean('is_price_overridden')->default(false)->after('original_unit_price');
            }
            if (!Schema::hasColumn('sales_invoice_items', 'override_reason')) {
                $table->string('override_reason', 500)->nullable()->after('is_price_overridden');
            }
            if (!Schema::hasColumn('sales_invoice_items', 'promo_discount_amount')) {
                $table->decimal('promo_discount_amount', 12, 2)->default(0.00)->after('discount_amount');
            }
            if (!Schema::hasColumn('sales_invoice_items', 'manual_discount_type')) {
                $table->string('manual_discount_type', 16)->nullable()->after('promo_discount_amount');
            }
            if (!Schema::hasColumn('sales_invoice_items', 'manual_discount_value')) {
                $table->decimal('manual_discount_value', 12, 2)->nullable()->after('manual_discount_type');
            }
            if (!Schema::hasColumn('sales_invoice_items', 'manual_discount_amount')) {
                $table->decimal('manual_discount_amount', 12, 2)->default(0.00)->after('manual_discount_value');
            }
            if (!Schema::hasColumn('sales_invoice_items', 'manual_discount_reason')) {
                $table->string('manual_discount_reason', 500)->nullable()->after('manual_discount_amount');
            }
            if (!Schema::hasColumn('sales_invoice_items', 'order_manual_discount_amount')) {
                $table->decimal('order_manual_discount_amount', 12, 2)->default(0.00)->after('manual_discount_reason');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sales_invoice_items', function (Blueprint $table) {
            $cols = array_filter([
                'original_unit_price',
                'is_price_overridden',
                'override_reason',
                'promo_discount_amount',
                'manual_discount_type',
                'manual_discount_value',
                'manual_discount_amount',
                'manual_discount_reason',
                'order_manual_discount_amount',
            ], fn ($c) => Schema::hasColumn('sales_invoice_items', $c));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('sales_invoices', function (Blueprint $table) {
            $cols = array_filter([
                'promo_discount_amount',
                'manual_discount_amount',
                'additional_charges_total',
                'pricing_breakdown',
            ], fn ($c) => Schema::hasColumn('sales_invoices', $c));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('order_amendments', function (Blueprint $table) {
            if (Schema::hasColumn('order_amendments', 'additional_charges_delta')) {
                $table->dropColumn('additional_charges_delta');
            }
        });

        Schema::table('order_items', function (Blueprint $table) {
            $cols = array_filter([
                'promo_discount_amount',
                'manual_discount_type',
                'manual_discount_value',
                'manual_discount_amount',
                'manual_discount_reason',
                'order_manual_discount_amount',
            ], fn ($c) => Schema::hasColumn('order_items', $c));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            $cols = array_filter([
                'promo_discount_amount',
                'manual_discount_amount',
                'order_manual_discount',
                'additional_charges',
                'additional_charges_total',
            ], fn ($c) => Schema::hasColumn('orders', $c));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
