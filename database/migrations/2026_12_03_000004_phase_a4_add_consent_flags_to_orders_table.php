<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store explicit per-order analytics & marketing consent booleans and Meta _fbp
     * captured at checkout (nullable so legacy/POS orders never invent consent).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('analytics_consent')->nullable()->after('ga_session_id');
            $table->boolean('marketing_consent')->nullable()->after('analytics_consent');
            $table->string('fbp', 120)->nullable()->after('marketing_consent');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'analytics_consent',
                'marketing_consent',
                'fbp',
            ]);
        });
    }
};
