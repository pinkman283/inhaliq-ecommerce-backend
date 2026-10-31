<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Fiscal Years Table
        if (!Schema::hasTable('fiscal_years')) {
            Schema::create('fiscal_years', function (Blueprint $table) {
                $table->id();
                $table->string('name', 100);
                $table->date('start_date');
                $table->date('end_date');
                $table->boolean('is_closed')->default(false)->index();
                $table->timestamp('closed_at')->nullable();
                $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['start_date', 'end_date']);
            });
        }

        // 2. Accounting Periods Table (Months 1-12 within Fiscal Year)
        if (!Schema::hasTable('accounting_periods')) {
            Schema::create('accounting_periods', function (Blueprint $table) {
                $table->id();
                $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->cascadeOnDelete();
                $table->unsignedTinyInteger('period_number');
                $table->string('period_name', 100);
                $table->date('start_date');
                $table->date('end_date');
                $table->enum('status', ['open', 'closing', 'closed'])->default('open')->index();
                $table->timestamp('closed_at')->nullable();
                $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['fiscal_year_id', 'period_number']);
                $table->index(['status', 'start_date', 'end_date']);
            });
        }

        // 3. Seed Current Fiscal Year (Bangladesh Fiscal Year: July 1 - June 30)
        $existingFy = DB::table('fiscal_years')->where('name', 'FY 2026-2027')->first();
        if (!$existingFy) {
            $fyId = DB::table('fiscal_years')->insertGetId([
                'name' => 'FY 2026-2027',
                'start_date' => '2026-07-01',
                'end_date' => '2027-06-30',
                'is_closed' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $periods = [
                ['period_number' => 1, 'period_name' => 'July 2026', 'start_date' => '2026-07-01', 'end_date' => '2026-07-31'],
                ['period_number' => 2, 'period_name' => 'August 2026', 'start_date' => '2026-08-01', 'end_date' => '2026-08-31'],
                ['period_number' => 3, 'period_name' => 'September 2026', 'start_date' => '2026-09-01', 'end_date' => '2026-09-30'],
                ['period_number' => 4, 'period_name' => 'October 2026', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31'],
                ['period_number' => 5, 'period_name' => 'November 2026', 'start_date' => '2026-11-01', 'end_date' => '2026-11-30'],
                ['period_number' => 6, 'period_name' => 'December 2026', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31'],
                ['period_number' => 7, 'period_name' => 'January 2027', 'start_date' => '2027-01-01', 'end_date' => '2027-01-31'],
                ['period_number' => 8, 'period_name' => 'February 2027', 'start_date' => '2027-02-01', 'end_date' => '2027-02-28'],
                ['period_number' => 9, 'period_name' => 'March 2027', 'start_date' => '2027-03-01', 'end_date' => '2027-03-31'],
                ['period_number' => 10, 'period_name' => 'April 2027', 'start_date' => '2027-04-01', 'end_date' => '2027-04-30'],
                ['period_number' => 11, 'period_name' => 'May 2027', 'start_date' => '2027-05-01', 'end_date' => '2027-05-31'],
                ['period_number' => 12, 'period_name' => 'June 2027', 'start_date' => '2027-06-01', 'end_date' => '2027-06-30'],
            ];

            foreach ($periods as $p) {
                DB::table('accounting_periods')->insert([
                    'fiscal_year_id' => $fyId,
                    'period_number' => $p['period_number'],
                    'period_name' => $p['period_name'],
                    'start_date' => $p['start_date'],
                    'end_date' => $p['end_date'],
                    'status' => 'open',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounting_periods');
        Schema::dropIfExists('fiscal_years');
    }
};

