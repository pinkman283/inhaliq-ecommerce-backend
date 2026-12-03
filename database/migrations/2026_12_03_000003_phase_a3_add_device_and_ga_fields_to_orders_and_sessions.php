<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add nullable device, OS, browser, and consent-gated GA4/session identifiers
     * to orders and traffic_sessions (no historical backfill).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('device_type', 20)->nullable()->after('ip_address');
            $table->string('os', 40)->nullable()->after('device_type');
            $table->string('browser', 40)->nullable()->after('os');
            $table->string('telemetry_session_id', 64)->nullable()->after('browser');
            $table->string('ga_client_id', 64)->nullable()->after('telemetry_session_id');
            $table->string('ga_session_id', 64)->nullable()->after('ga_client_id');

            $table->index('device_type', 'idx_orders_device_type');
            $table->index('os', 'idx_orders_os');
            $table->index('browser', 'idx_orders_browser');
        });

        Schema::table('traffic_sessions', function (Blueprint $table) {
            $table->string('os', 40)->nullable()->after('device_type');
            $table->string('browser', 40)->nullable()->after('os');
            $table->string('ga_client_id', 64)->nullable()->after('ttclid');
            $table->string('ga_session_id', 64)->nullable()->after('ga_client_id');

            $table->index('os', 'idx_traffic_sessions_os');
            $table->index('browser', 'idx_traffic_sessions_browser');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('idx_orders_device_type');
            $table->dropIndex('idx_orders_os');
            $table->dropIndex('idx_orders_browser');
            $table->dropColumn([
                'device_type',
                'os',
                'browser',
                'telemetry_session_id',
                'ga_client_id',
                'ga_session_id',
            ]);
        });

        Schema::table('traffic_sessions', function (Blueprint $table) {
            $table->dropIndex('idx_traffic_sessions_os');
            $table->dropIndex('idx_traffic_sessions_browser');
            $table->dropColumn([
                'os',
                'browser',
                'ga_client_id',
                'ga_session_id',
            ]);
        });
    }
};
