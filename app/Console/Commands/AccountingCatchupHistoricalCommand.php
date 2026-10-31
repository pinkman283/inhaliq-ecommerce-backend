<?php

namespace App\Console\Commands;

use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\AccountingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AccountingCatchupHistoricalCommand extends Command
{
    protected $signature = 'accounting:catchup-historical {--dry-run : Preview proposed historical catch-up entries without writing} {--force : Execute and post historical catch-up journal entries}';

    protected $description = 'Safely and non-destructively catch up historical opening inventory, completed payments, and delivered orders into the double-entry General Ledger.';

    public function handle(AccountingService $accountingService): int
    {
        $dryRun = $this->option('dry-run') || !$this->option('force');

        $this->info('===============================================================');
        $this->info(' INHALIQ ACCRUAL ACCOUNTING: HISTORICAL GL CATCH-UP MIGRATION ');
        $this->info('===============================================================');

        if ($dryRun) {
            $this->warn('MODE: DRY-RUN (Previewing changes. No records will be modified).');
            $this->line('To apply changes, run with: php artisan accounting:catchup-historical --force');
        } else {
            $this->alert('MODE: EXECUTE -- Posting authoritative journal entries to GL.');
        }

        $this->newLine();

        // -----------------------------------------------------------------
        // STEP 1: Opening Inventory Asset Capitalization
        // -----------------------------------------------------------------
        $this->info('[Step 1/3] Evaluating Physical Opening Inventory Valuation...');

        $variantStock = ProductVariant::where('stock_quantity', '>', 0)->get();
        $totalVariantVal = 0;
        $totalVariantQty = 0;
        foreach ($variantStock as $v) {
            $cost = (float) ($v->cost_price > 0 ? $v->cost_price : ($v->product?->cost_price ?: 0));
            $qty = (int) $v->stock_quantity;
            $totalVariantVal += ($qty * $cost);
            $totalVariantQty += $qty;
        }

        $variantsWithProd = ProductVariant::pluck('product_id')->unique()->toArray();
        $simpleProducts = Product::whereNotIn('id', $variantsWithProd)->where('stock_quantity', '>', 0)->get();
        $totalSimpleVal = 0;
        $totalSimpleQty = 0;
        foreach ($simpleProducts as $p) {
            $cost = (float) $p->cost_price;
            $qty = (int) $p->stock_quantity;
            $totalSimpleVal += ($qty * $cost);
            $totalSimpleQty += $qty;
        }

        $totalOpeningInventory = round($totalVariantVal + $totalSimpleVal, 2);
        $totalOpeningQty = $totalVariantQty + $totalSimpleQty;

        $existingInvJe = JournalEntry::where('idempotency_key', 'ADJ-2026-INV-OPENING')->first();

        if ($existingInvJe) {
            $this->line("  ✓ Opening inventory already capitalized in Entry #{$existingInvJe->entry_number}. Skipping.");
        } else {
            $this->line(sprintf("  • Physical stock units: %d across variants and simple products", $totalOpeningQty));
            $this->line(sprintf("  • Opening inventory asset value: ৳%s", number_format($totalOpeningInventory, 2)));

            if (!$dryRun && $totalOpeningInventory > 0) {
                $inventoryCoa = ChartOfAccount::firstOrCreate(
                    ['account_code' => '1200'],
                    ['account_name' => 'Merchandise Inventory', 'account_type' => 'asset', 'normal_balance' => 'debit', 'status' => 'active']
                );
                $equityCoa = ChartOfAccount::firstOrCreate(
                    ['account_code' => '3000'],
                    ['account_name' => 'Opening Balance Equity', 'account_type' => 'equity', 'normal_balance' => 'credit', 'status' => 'active']
                );

                $header = [
                    'entry_date' => '2026-07-01', // Fiscal Year 2026-2027 opening
                    'reference_type' => 'HistoricalInventoryOpening',
                    'reference_id' => 1,
                    'narration' => "Initial Physical Inventory Capitalization ({$totalOpeningQty} units)",
                    'idempotency_key' => 'ADJ-2026-INV-OPENING',
                    'source_module' => 'OPENING_BALANCE',
                ];

                $lines = [
                    [
                        'chart_of_account_id' => $inventoryCoa->id,
                        'account_code' => '1200',
                        'debit' => $totalOpeningInventory,
                        'credit' => 0.00,
                        'memo' => "Opening asset capitalization for {$totalOpeningQty} units",
                    ],
                    [
                        'chart_of_account_id' => $equityCoa->id,
                        'account_code' => '3000',
                        'debit' => 0.00,
                        'credit' => $totalOpeningInventory,
                        'memo' => "Owner's initial inventory contribution equity",
                    ],
                ];

                $entry = $accountingService->postJournalEntry($header, $lines);

                $this->info("  ✓ Successfully posted Opening Inventory JE #{$entry->entry_number} (Debit: ৳{$totalOpeningInventory} / Credit: ৳{$totalOpeningInventory})");
            }
        }

        $this->newLine();

        // -----------------------------------------------------------------
        // STEP 2: Completed Customer Payments Catch-up
        // -----------------------------------------------------------------
        $this->info('[Step 2/3] Processing Historical Completed Order Payments...');

        $payments = OrderPayment::whereIn('status', ['completed', 'successful', 'success'])
            ->orderBy('id', 'asc')
            ->get();

        $postedPayCount = 0;
        $skippedPayCount = 0;
        $totalPayAmount = 0;

        foreach ($payments as $payment) {
            $key = "ORD-PAY-{$payment->id}";
            if (JournalEntry::where('idempotency_key', $key)->exists()) {
                $skippedPayCount++;
                continue;
            }

            $totalPayAmount += (float) $payment->amount;

            if (!$dryRun) {
                $entry = $accountingService->postOrderPayment($payment);
                if ($entry) {
                    $postedPayCount++;
                }
            } else {
                $postedPayCount++;
            }
        }

        $this->line(sprintf("  • Completed payments found: %d (Total: ৳%s)", $payments->count(), number_format($totalPayAmount, 2)));
        $this->line(sprintf("  • Already in GL: %d", $skippedPayCount));
        $this->line(sprintf("  • %s: %d", $dryRun ? 'Ready to post' : 'Successfully posted', $postedPayCount));

        $this->newLine();

        // -----------------------------------------------------------------
        // STEP 3: Historical Delivered Orders Catch-up
        // -----------------------------------------------------------------
        $this->info('[Step 3/3] Processing Delivered Orders (Revenue & COGS Recognition)...');

        $orders = Order::where(function ($q) {
            $q->where('order_status', 'delivered')
                ->orWhere('order_source', 'pos');
        })
            ->orderBy('id', 'asc')
            ->get();

        $postedOrderCount = 0;
        $skippedOrderCount = 0;
        $totalOrderAmount = 0;

        foreach ($orders as $order) {
            $key = "ORD-SALE-{$order->id}";
            if (JournalEntry::where('idempotency_key', $key)->exists()) {
                $skippedOrderCount++;
                continue;
            }

            $totalOrderAmount += (float) $order->total_amount;

            if (!$dryRun) {
                $entry = $accountingService->postOrderSale($order);
                if ($entry) {
                    $postedOrderCount++;
                }
            } else {
                $postedOrderCount++;
            }
        }

        $this->line(sprintf("  • Delivered/POS orders found: %d (Total: ৳%s)", $orders->count(), number_format($totalOrderAmount, 2)));
        $this->line(sprintf("  • Already in GL: %d", $skippedOrderCount));
        $this->line(sprintf("  • %s: %d", $dryRun ? 'Ready to post' : 'Successfully posted', $postedOrderCount));

        $this->newLine();

        // -----------------------------------------------------------------
        // GL Trial Balance Verification
        // -----------------------------------------------------------------
        $this->info('===============================================================');
        $this->info(' GENERAL LEDGER POST-CATCHUP AUDIT & TRIAL BALANCE VERIFICATION ');
        $this->info('===============================================================');

        $totalDebit = (float) JournalEntryLine::sum('debit');
        $totalCredit = (float) JournalEntryLine::sum('credit');
        $difference = round(abs($totalDebit - $totalCredit), 2);

        $this->line(sprintf('Total Journal Entries in Ledger : %d', JournalEntry::count()));
        $this->line(sprintf('Total General Ledger Lines      : %d', JournalEntryLine::count()));
        $this->line(sprintf('Total Debits                    : ৳%s', number_format($totalDebit, 2)));
        $this->line(sprintf('Total Credits                   : ৳%s', number_format($totalCredit, 2)));
        $this->line(sprintf('Net Variance (Imbalance)        : ৳%s', number_format($difference, 2)));

        if ($difference === 0.00) {
            $this->info('STATUS: PERFECT ACCRUAL LEDGER BALANCE [Total Debits == Total Credits]');
            return Command::SUCCESS;
        } else {
            $this->error("STATUS: UNBALANCED LEDGER DETECTED! Difference of ৳{$difference}");
            return Command::FAILURE;
        }
    }
}
