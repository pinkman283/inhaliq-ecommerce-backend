<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Expand orders and traffic_sessions with full Phase A2 journey attribution
     * (UTM term/content, click IDs, landing page, and immutable first-touch fields).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('utm_term', 150)->nullable()->after('utm_campaign');
            $table->string('utm_content', 150)->nullable()->after('utm_term');
            $table->string('fbclid', 160)->nullable()->after('utm_content');
            $table->string('gclid', 160)->nullable()->after('fbclid');
            $table->string('ttclid', 160)->nullable()->after('gclid');
            $table->string('landing_page', 255)->nullable()->after('referrer_host');

            $table->string('first_touch_channel', 40)->nullable()->after('landing_page');
            $table->string('first_touch_source', 100)->nullable()->after('first_touch_channel');
            $table->string('first_touch_medium', 100)->nullable()->after('first_touch_source');
            $table->string('first_touch_campaign', 100)->nullable()->after('first_touch_medium');
            $table->string('first_touch_term', 150)->nullable()->after('first_touch_campaign');
            $table->string('first_touch_content', 150)->nullable()->after('first_touch_term');
            $table->string('first_touch_referrer_host', 120)->nullable()->after('first_touch_content');
            $table->string('first_touch_landing_page', 255)->nullable()->after('first_touch_referrer_host');
            $table->timestamp('first_touch_at')->nullable()->after('first_touch_landing_page');
            $table->timestamp('last_touch_at')->nullable()->after('first_touch_at');

            $table->index('first_touch_channel', 'idx_orders_first_touch_channel');
            $table->index('first_touch_at', 'idx_orders_first_touch_at');
        });

        Schema::table('traffic_sessions', function (Blueprint $table) {
            $table->string('utm_term', 150)->nullable()->after('utm_campaign');
            $table->string('utm_content', 150)->nullable()->after('utm_term');
            $table->string('ttclid', 160)->nullable()->after('utm_content');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('idx_orders_first_touch_channel');
            $table->dropIndex('idx_orders_first_touch_at');
            $table->dropColumn([
                'utm_term',
                'utm_content',
                'fbclid',
                'gclid',
                'ttclid',
                'landing_page',
                'first_touch_channel',
                'first_touch_source',
                'first_touch_medium',
                'first_touch_campaign',
                'first_touch_term',
                'first_touch_content',
                'first_touch_referrer_host',
                'first_touch_landing_page',
                'first_touch_at',
                'last_touch_at',
            ]);
        });

        Schema::table('traffic_sessions', function (Blueprint $table) {
            $table->dropColumn([
                'utm_term',
                'utm_content',
                'ttclid',
            ]);
        });
    }
};
