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
        Schema::table('journal_entries', function (Blueprint $table) {
            if (!Schema::hasColumn('journal_entries', 'posted_at')) {
                $table->timestamp('posted_at')->nullable()->after('status');
            }
            if (!Schema::hasColumn('journal_entries', 'posted_by_user_id')) {
                $table->foreignId('posted_by_user_id')->nullable()->after('posted_at')->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('journal_entries', 'is_reversed')) {
                $table->boolean('is_reversed')->default(false)->after('posted_by_user_id')->index();
            }
            if (!Schema::hasColumn('journal_entries', 'reversal_entry_id')) {
                $table->foreignId('reversal_entry_id')->nullable()->after('is_reversed')->constrained('journal_entries')->nullOnDelete();
            }
            if (!Schema::hasColumn('journal_entries', 'idempotency_key')) {
                $table->string('idempotency_key', 120)->nullable()->unique()->after('reversal_entry_id');
            }
            if (!Schema::hasColumn('journal_entries', 'source_module')) {
                $table->string('source_module', 50)->nullable()->after('idempotency_key')->index();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropForeign(['posted_by_user_id']);
            $table->dropForeign(['reversal_entry_id']);
            $table->dropColumn([
                'posted_at',
                'posted_by_user_id',
                'is_reversed',
                'reversal_entry_id',
                'idempotency_key',
                'source_module',
            ]);
        });
    }
};

