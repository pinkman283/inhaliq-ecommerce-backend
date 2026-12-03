<?php

namespace Tests\Unit;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ErpControlsPhase8Test extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('ecommerce_test', DB::connection()->getDatabaseName());
    }

    public function test_high_value_manual_je_queues_for_approval_and_enforces_maker_checker_sod(): void
    {
        $maker = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['accounting.view', 'accounting.manage'],
        ]);
        $makerAlsoCheckerPerm = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['accounting.view', 'accounting.manage', 'accounting.approve'],
        ]);
        $checker = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['accounting.view', 'accounting.approve'],
        ]);

        // Small manual JE (< 50,000) posts immediately with 201
        Sanctum::actingAs($maker, ['admin:access']);
        $this->postJson('/api/admin/accounting/ledger/journal-entry', [
            'entry_date' => date('Y-m-d'),
            'narration' => 'Small routine adjustment',
            'lines' => [
                ['account_code' => '6090', 'debit' => 500, 'credit' => 0],
                ['account_code' => '1010', 'debit' => 0, 'credit' => 500],
            ],
        ])->assertStatus(201)->assertJsonPath('requires_approval', false)->assertJsonPath('entry.status', 'posted');

        // High-value manual JE (>= 50,000) queues as draft pending approval
        Sanctum::actingAs($makerAlsoCheckerPerm, ['admin:access']);
        $queued = $this->postJson('/api/admin/accounting/ledger/journal-entry', [
            'entry_date' => date('Y-m-d'),
            'narration' => 'High value capital reclass',
            'lines' => [
                ['account_code' => '1500', 'debit' => 60000, 'credit' => 0],
                ['account_code' => '1020', 'debit' => 0, 'credit' => 60000],
            ],
        ])->assertStatus(202)->assertJsonPath('requires_approval', true)->assertJsonPath('entry.status', 'draft');

        $jeId = (int) $queued->json('entry.id');

        // Appears in unified Pending Approvals Inbox
        $inbox = $this->getJson('/api/admin/accounting/controls/approvals')
            ->assertStatus(200)
            ->json('approvals.items');
        $this->assertTrue(collect($inbox)->contains(fn ($i) => $i['entity_type'] === 'ManualJournalEntry' && (int) $i['id'] === $jeId));

        // Maker CANNOT approve their own JE even when holding accounting.approve permission
        $this->postJson("/api/admin/accounting/controls/manual-je/{$jeId}/approve")
            ->assertStatus(422);

        // Distinct Checker approves cleanly -> status transitions to posted & AuditLog written
        Sanctum::actingAs($checker, ['admin:access']);
        $this->postJson("/api/admin/accounting/controls/manual-je/{$jeId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('entry.status', 'posted');

        $this->assertTrue(
            AuditLog::where('action', 'accounting.manual_je_approved')
                ->where('entity_type', 'JournalEntry')
                ->where('entity_id', $jeId)
                ->exists()
        );
    }

    public function test_sod_scanner_flags_conflicting_staff_permissions_and_allows_clean_separation(): void
    {
        $cleanStaff = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['accounting.view', 'accounting.manage'],
        ]);
        $conflictedStaff = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['inventory.manage', 'inventory.approve', 'accounting.manage', 'accounting.fiscal_close'],
        ]);

        Sanctum::actingAs($cleanStaff, ['admin:access']);
        $res = $this->getJson('/api/admin/accounting/controls/sod-conflicts')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $conflicts = collect($res->json('sod.conflicts'));
        $this->assertFalse($conflicts->contains('user_id', $cleanStaff->id));
        $this->assertTrue($conflicts->contains(fn ($c) => $c['user_id'] === $conflictedStaff->id && $c['rule_code'] === 'SOD-INV'));
        $this->assertTrue($conflicts->contains(fn ($c) => $c['user_id'] === $conflictedStaff->id && $c['rule_code'] === 'SOD-FIN-JE'));
    }

    public function test_financial_audit_logs_cannot_be_bulk_purged_and_feed_returns_erp_events(): void
    {
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $protectedLog = AuditLog::log($superAdmin, 'accounting.manual_je_approved', 'JournalEntry', 1, 'Protected GL entry log');
        $nonFinancialLog = AuditLog::log($superAdmin, 'cms.banner_updated', 'Banner', 5, 'Non-financial banner update');

        Sanctum::actingAs($superAdmin, ['admin:access']);

        // Refuses purging protected financial audit log even for super_admin
        $this->postJson('/api/admin/audit-logs/bulk-delete', ['ids' => [$protectedLog->id]])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PROTECTED_FINANCIAL_AUDIT_LOG');
        $this->assertTrue(AuditLog::where('id', $protectedLog->id)->exists());

        // Non-financial log can still be purged cleanly
        $this->postJson('/api/admin/audit-logs/bulk-delete', ['ids' => [$nonFinancialLog->id]])
            ->assertStatus(200)
            ->assertJsonPath('deleted_count', 1);

        // Financial audit feed returns the protected log
        $feed = $this->getJson('/api/admin/accounting/controls/audit-feed?search=Protected')
            ->assertStatus(200)
            ->json('audit.logs');
        $this->assertTrue(collect($feed)->contains('id', $protectedLog->id));
    }

    public function test_exception_monitor_detects_exceptions_and_deduplicates_alerts(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $coa1020 = \App\Models\ChartOfAccount::where('account_code', '1020')->firstOrFail();

        // Force an intentionally imbalanced posted JE to verify critical detection
        $je = \App\Models\JournalEntry::create([
            'entry_number' => 'JE-T84-ERR-' . uniqid(),
            'entry_date' => date('Y-m-d'),
            'narration' => 'Simulated corrupted entry',
            'status' => 'posted',
            'posted_at' => now(),
        ]);
        \App\Models\JournalEntryLine::create([
            'journal_entry_id' => $je->id,
            'chart_of_account_id' => $coa1020->id,
            'debit' => 500.00,
            'credit' => 0.00,
            'memo' => 'Missing balancing line',
        ]);

        Sanctum::actingAs($admin, ['admin:access']);
        $res1 = $this->postJson('/api/admin/accounting/controls/exceptions/scan', ['dispatch_alerts' => true])
            ->assertStatus(200)
            ->assertJsonPath('health.overall_status', 'critical');

        $codes = collect($res1->json('health.exceptions'))->pluck('code');
        $this->assertTrue($codes->contains('UNBALANCED_POSTED_JES'));
        $this->assertGreaterThan(0, (int) $res1->json('health.summary.notifications_dispatched'));

        // Immediate re-scan must deduplicate (0 new alerts sent for same codes within 24h)
        $res2 = $this->postJson('/api/admin/accounting/controls/exceptions/scan', ['dispatch_alerts' => true])
            ->assertStatus(200);
        $this->assertSame(0, (int) $res2->json('health.summary.notifications_dispatched'));

        // Artisan command works cleanly
        $this->artisan('erp:scan-exceptions')->assertExitCode(0);
    }

    public function test_phase8_controls_endpoints_enforce_rbac(): void
    {
        $unprivileged = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['products.view'],
        ]);
        $viewer = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['accounting.view'],
        ]);

        Sanctum::actingAs($unprivileged, ['admin:access']);
        $this->getJson('/api/admin/accounting/controls/approvals')->assertStatus(403);
        $this->getJson('/api/admin/accounting/controls/sod-conflicts')->assertStatus(403);
        $this->getJson('/api/admin/accounting/controls/audit-feed')->assertStatus(403);
        $this->getJson('/api/admin/accounting/controls/exceptions')->assertStatus(403);

        Sanctum::actingAs($viewer, ['admin:access']);
        $this->getJson('/api/admin/accounting/controls/approvals')->assertStatus(200);
        $this->getJson('/api/admin/accounting/controls/sod-conflicts')->assertStatus(200);
        $this->getJson('/api/admin/accounting/controls/audit-feed')->assertStatus(200);
        $this->getJson('/api/admin/accounting/controls/exceptions')->assertStatus(200);
    }
}
