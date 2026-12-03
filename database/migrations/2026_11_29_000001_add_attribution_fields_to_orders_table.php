<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'origin_type')) {
                $table->string('origin_type', 20)->default('web')->after('order_source')->index();
            }
            if (!Schema::hasColumn('orders', 'source_domain')) {
                $table->string('source_domain', 150)->nullable()->after('origin_type')->index();
            }
            if (!Schema::hasColumn('orders', 'acquisition_channel')) {
                $table->string('acquisition_channel', 50)->nullable()->after('source_domain')->index();
            }
            if (!Schema::hasColumn('orders', 'utm_source')) {
                $table->string('utm_source', 100)->nullable()->after('acquisition_channel');
            }
            if (!Schema::hasColumn('orders', 'utm_medium')) {
                $table->string('utm_medium', 100)->nullable()->after('utm_source');
            }
            if (!Schema::hasColumn('orders', 'utm_campaign')) {
                $table->string('utm_campaign', 100)->nullable()->after('utm_medium');
            }
            if (!Schema::hasColumn('orders', 'referrer_host')) {
                $table->string('referrer_host', 150)->nullable()->after('utm_campaign');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $cols = [
                'referrer_host',
                'utm_campaign',
                'utm_medium',
                'utm_source',
                'acquisition_channel',
                'source_domain',
                'origin_type',
            ];

            foreach ($cols as $col) {
                if (Schema::hasColumn('orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
