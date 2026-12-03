<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist first-touch and last-touch attribution on captured checkout leads.
     */
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('acquisition_channel', 40)->nullable()->after('source');
            $table->string('utm_source', 100)->nullable()->after('acquisition_channel');
            $table->string('utm_medium', 100)->nullable()->after('utm_source');
            $table->string('utm_campaign', 100)->nullable()->after('utm_medium');
            $table->string('utm_term', 150)->nullable()->after('utm_campaign');
            $table->string('utm_content', 150)->nullable()->after('utm_term');
            $table->string('fbclid', 160)->nullable()->after('utm_content');
            $table->string('gclid', 160)->nullable()->after('fbclid');
            $table->string('ttclid', 160)->nullable()->after('gclid');
            $table->string('referrer_host', 120)->nullable()->after('ttclid');
            $table->string('landing_page', 255)->nullable()->after('referrer_host');
            $table->string('first_touch_channel', 40)->nullable()->after('landing_page');
            $table->string('first_touch_source', 100)->nullable()->after('first_touch_channel');
            $table->string('first_touch_campaign', 100)->nullable()->after('first_touch_source');
            $table->string('first_touch_landing_page', 255)->nullable()->after('first_touch_campaign');
            $table->timestamp('first_touch_at')->nullable()->after('first_touch_landing_page');
            $table->timestamp('last_touch_at')->nullable()->after('first_touch_at');

            $table->index('acquisition_channel', 'idx_leads_acquisition_channel');
            $table->index('first_touch_channel', 'idx_leads_first_touch_channel');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex('idx_leads_acquisition_channel');
            $table->dropIndex('idx_leads_first_touch_channel');
            $table->dropColumn([
                'acquisition_channel',
                'utm_source',
                'utm_medium',
                'utm_campaign',
                'utm_term',
                'utm_content',
                'fbclid',
                'gclid',
                'ttclid',
                'referrer_host',
                'landing_page',
                'first_touch_channel',
                'first_touch_source',
                'first_touch_campaign',
                'first_touch_landing_page',
                'first_touch_at',
                'last_touch_at',
            ]);
        });
    }
};
