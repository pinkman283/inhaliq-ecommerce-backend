<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_payments') && !Schema::hasColumn('order_payments', 'order_return_id')) {
            Schema::table('order_payments', function (Blueprint $table) {
                $table->unsignedBigInteger('order_return_id')->nullable()->after('order_id')->index();
            });
        }

        if (Schema::hasTable('order_returns')) {
            Schema::table('order_returns', function (Blueprint $table) {
                if (!Schema::hasColumn('order_returns', 'cancelled_at')) {
                    $table->timestamp('cancelled_at')->nullable()->after('resolved_at');
                }
                if (!Schema::hasColumn('order_returns', 'cancelled_by_user_id')) {
                    $table->unsignedBigInteger('cancelled_by_user_id')->nullable()->after('cancelled_at')->index();
                }
                if (!Schema::hasColumn('order_returns', 'cancellation_reason')) {
                    $table->string('cancellation_reason', 500)->nullable()->after('cancelled_by_user_id');
                }
            });
        }

        if (Schema::hasTable('expenses')) {
            if (DB::getDriverName() === 'mysql') {
                DB::statement("ALTER TABLE expenses MODIFY COLUMN status ENUM('draft', 'recorded', 'approved', 'cancelled') NOT NULL DEFAULT 'recorded'");
            }

            Schema::table('expenses', function (Blueprint $table) {
                if (!Schema::hasColumn('expenses', 'cancelled_at')) {
                    $table->timestamp('cancelled_at')->nullable()->after('status');
                }
                if (!Schema::hasColumn('expenses', 'cancelled_by_user_id')) {
                    $table->unsignedBigInteger('cancelled_by_user_id')->nullable()->after('cancelled_at')->index();
                }
                if (!Schema::hasColumn('expenses', 'cancellation_reason')) {
                    $table->string('cancellation_reason', 500)->nullable()->after('cancelled_by_user_id');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('order_payments') && Schema::hasColumn('order_payments', 'order_return_id')) {
            Schema::table('order_payments', function (Blueprint $table) {
                $table->dropIndex(['order_return_id']);
                $table->dropColumn('order_return_id');
            });
        }

        if (Schema::hasTable('order_returns')) {
            Schema::table('order_returns', function (Blueprint $table) {
                if (Schema::hasColumn('order_returns', 'cancelled_by_user_id')) {
                    $table->dropIndex(['cancelled_by_user_id']);
                }
                $cols = array_values(array_filter([
                    Schema::hasColumn('order_returns', 'cancelled_at') ? 'cancelled_at' : null,
                    Schema::hasColumn('order_returns', 'cancelled_by_user_id') ? 'cancelled_by_user_id' : null,
                    Schema::hasColumn('order_returns', 'cancellation_reason') ? 'cancellation_reason' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('expenses')) {
            Schema::table('expenses', function (Blueprint $table) {
                if (Schema::hasColumn('expenses', 'cancelled_by_user_id')) {
                    $table->dropIndex(['cancelled_by_user_id']);
                }
                $cols = array_values(array_filter([
                    Schema::hasColumn('expenses', 'cancelled_at') ? 'cancelled_at' : null,
                    Schema::hasColumn('expenses', 'cancelled_by_user_id') ? 'cancelled_by_user_id' : null,
                    Schema::hasColumn('expenses', 'cancellation_reason') ? 'cancellation_reason' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });

            if (DB::getDriverName() === 'mysql') {
                $hasDraft = DB::table('expenses')->where('status', 'draft')->exists();
                if (!$hasDraft) {
                    DB::statement("ALTER TABLE expenses MODIFY COLUMN status ENUM('recorded', 'approved', 'cancelled') NOT NULL DEFAULT 'recorded'");
                }
            }
        }
    }
};
