<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sales_invoices')) {
            return;
        }

        // 1. Add a regular index on order_id BEFORE dropping sales_invoices_order_id_unique
        // because InnoDB FK sales_invoices_order_id_foreign requires an index starting with order_id.
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->index('order_id', 'sales_invoices_order_id_idx');
        });

        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->dropUnique('sales_invoices_order_id_unique');
        });

        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->unsignedInteger('revision_number')->default(1)->after('status');
            $table->unsignedBigInteger('previous_invoice_id')->nullable()->after('revision_number');
            $table->unsignedBigInteger('superseded_by_invoice_id')->nullable()->after('previous_invoice_id');

            $table->unique(['order_id', 'revision_number'], 'sales_invoices_order_revision_unique');

            $table->foreign('previous_invoice_id', 'sales_invoices_previous_invoice_id_foreign')
                ->references('id')
                ->on('sales_invoices')
                ->nullOnDelete();

            $table->foreign('superseded_by_invoice_id', 'sales_invoices_superseded_by_invoice_id_foreign')
                ->references('id')
                ->on('sales_invoices')
                ->nullOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE `sales_invoices`
                ADD COLUMN `active_issued_order_id` BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `status` = 'issued' THEN `order_id` ELSE NULL END) STORED AFTER `order_id`,
                ADD COLUMN `active_draft_order_id` BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN `status` = 'draft' THEN `order_id` ELSE NULL END) STORED AFTER `active_issued_order_id`,
                ADD UNIQUE KEY `sales_invoices_active_issued_order_unique` (`active_issued_order_id`),
                ADD UNIQUE KEY `sales_invoices_active_draft_order_unique` (`active_draft_order_id`)
            SQL);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('sales_invoices')) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE `sales_invoices`
                DROP INDEX `sales_invoices_active_issued_order_unique`,
                DROP INDEX `sales_invoices_active_draft_order_unique`,
                DROP COLUMN `active_issued_order_id`,
                DROP COLUMN `active_draft_order_id`
            SQL);
        }

        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->dropForeign('sales_invoices_previous_invoice_id_foreign');
            $table->dropForeign('sales_invoices_superseded_by_invoice_id_foreign');
            $table->dropUnique('sales_invoices_order_revision_unique');
            $table->dropColumn(['previous_invoice_id', 'superseded_by_invoice_id', 'revision_number']);
        });

        // Re-establish 1:1 unique index before removing helper index needed by the FK.
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->unique('order_id', 'sales_invoices_order_id_unique');
        });

        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->dropIndex('sales_invoices_order_id_idx');
        });
    }
};
