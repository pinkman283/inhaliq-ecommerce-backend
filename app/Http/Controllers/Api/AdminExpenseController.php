<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Services\AccountingService;
use App\Services\DocumentSequenceService;
use App\Services\IdempotencyService;
use App\Services\PeriodLockGuard;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AdminExpenseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'expenses.view', 'expenses.manage');

        $query = Expense::with([
            'category.chartOfAccount:id,account_code,account_name,account_type',
            'bankAccount.chartOfAccount:id,account_code,account_name,account_type',
            'payeeVendor:id,name,company_name',
            'createdByUser:id,name,email',
            'journalEntry:id,entry_number,entry_date',
            'reversalJournalEntry:id,entry_number,entry_date',
        ])->latest('expense_date')->latest('id');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('expense_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('payee_name', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category_id') && $request->input('category_id') !== 'all') {
            $query->where('expense_category_id', $request->input('category_id'));
        }

        if ($request->filled('bank_account_id') && $request->input('bank_account_id') !== 'all') {
            $query->where('bank_account_id', (int) $request->input('bank_account_id'));
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('expense_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('expense_date', '<=', $request->input('date_to'));
        }

        $perPage = (int) $request->input('per_page', 25);
        $expenses = $query->paginate($perPage);

        // Posted Expense Stats only (exclude both draft & cancelled)
        $statsQuery = Expense::whereNotIn('status', ['draft', 'cancelled']);
        if ($request->filled('date_from')) {
            $statsQuery->whereDate('expense_date', '>=', $request->input('date_from'));
        }
        if ($request->filled('date_to')) {
            $statsQuery->whereDate('expense_date', '<=', $request->input('date_to'));
        }

        $totalExpenses = (float) $statsQuery->sum('amount');
        $thisMonthExpenses = (float) Expense::whereNotIn('status', ['draft', 'cancelled'])
            ->whereMonth('expense_date', now()->month)
            ->whereYear('expense_date', now()->year)
            ->sum('amount');

        return response()->json([
            'expenses' => $expenses,
            'stats' => [
                'total_expenses' => round($totalExpenses, 2),
                'this_month_expenses' => round($thisMonthExpenses, 2),
                'total_recorded_count' => Expense::whereNotIn('status', ['draft', 'cancelled'])->count(),
                'draft_count' => Expense::where('status', 'draft')->count(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'expenses.manage');

        $validated = $request->validate([
            'expense_category_id' => 'required|exists:expense_categories,id',
            'title' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
            'expense_date' => 'required|date',
            'payee_vendor_id' => 'nullable|exists:vendors,id',
            'payee_name' => 'nullable|string|max:255',
            'payment_method' => 'required|string|max:50',
            'bank_account_id' => 'nullable|integer|exists:bank_accounts,id',
            'reference_number' => 'nullable|string|max:100',
            'receipt_attachment_url' => 'nullable|string|max:1000',
            'notes' => 'nullable|string|max:2000',
            'status' => 'required|in:draft,recorded,approved',
        ]);

        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'expense_create:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                $validated,
                function () use ($request, $validated) {
                    return DB::transaction(function () use ($request, $validated) {
                        PeriodLockGuard::assertOpen($validated['expense_date']);

                        $category = ExpenseCategory::with('chartOfAccount')
                            ->where('id', $validated['expense_category_id'])
                            ->lockForUpdate()
                            ->firstOrFail();

                        if (!$category->is_active) {
                            throw new InvalidArgumentException("Expense category '{$category->name}' is inactive.");
                        }
                        if ($category->chartOfAccount && $category->chartOfAccount->account_type !== 'expense') {
                            throw new InvalidArgumentException("Category '{$category->name}' is linked to a non-expense account.");
                        }

                        $resolvedBankAccountId = $this->resolveAndValidateBankAccountId(
                            isset($validated['bank_account_id']) ? (int) $validated['bank_account_id'] : null,
                            $validated['payment_method'],
                            $validated['status'] !== 'draft'
                        );

                        $expenseNumber = DocumentSequenceService::nextExpenseNumber();

                        $expense = Expense::create(array_merge($validated, [
                            'bank_account_id' => $resolvedBankAccountId,
                            'expense_number' => $expenseNumber,
                            'created_by_user_id' => $request->user()->id,
                        ]));

                        if ($expense->status !== 'draft') {
                            AccountingService::postExpense($expense);
                        }

                        AuditLog::log(
                            $request->user(),
                            'expense.recorded',
                            'Expense',
                            $expense->id,
                            "Recorded operating expense {$expense->expense_number} ('{$expense->title}') for ৳{$expense->amount}.",
                            null,
                            $expense->fresh()->toArray()
                        );

                        return response()->json([
                            'message' => "Operating expense {$expense->expense_number} recorded successfully.",
                            'expense' => $expense->fresh([
                                'category.chartOfAccount',
                                'bankAccount.chartOfAccount',
                                'payeeVendor',
                                'journalEntry:id,entry_number,entry_date',
                            ]),
                        ], 201);
                    });
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'expenses.manage');

        $validated = $request->validate([
            'expense_category_id' => 'sometimes|required|exists:expense_categories,id',
            'title' => 'sometimes|required|string|max:255',
            'amount' => 'sometimes|required|numeric|min:0.01',
            'expense_date' => 'sometimes|required|date',
            'payee_vendor_id' => 'nullable|exists:vendors,id',
            'payee_name' => 'nullable|string|max:255',
            'payment_method' => 'sometimes|required|string|max:50',
            'bank_account_id' => 'nullable|integer|exists:bank_accounts,id',
            'reference_number' => 'nullable|string|max:100',
            'receipt_attachment_url' => 'nullable|string|max:1000',
            'notes' => 'nullable|string|max:2000',
            'status' => 'sometimes|required|in:draft,recorded,approved,cancelled',
            'cancellation_reason' => 'nullable|string|max:500',
            'reversal_date' => 'nullable|date',
        ]);

        try {
            $expense = DB::transaction(function () use ($request, $id, $validated) {
                $expense = Expense::where('id', $id)->lockForUpdate()->firstOrFail();
                $oldValues = $expense->toArray();
                $isPosted = $expense->isPostedToLedger() || $expense->status !== 'draft';

                if ($expense->status === 'cancelled') {
                    throw new InvalidArgumentException("Cancelled expense {$expense->expense_number} cannot be modified.");
                }

                if ($isPosted) {
                    foreach (['expense_category_id', 'amount', 'expense_date', 'payment_method', 'bank_account_id'] as $immutableField) {
                        if (array_key_exists($immutableField, $validated)) {
                            if ($immutableField === 'amount') {
                                if (round((float) $validated['amount'], 2) !== round((float) $expense->amount, 2)) {
                                    throw new InvalidArgumentException("Cannot alter the amount of a posted expense ({$expense->expense_number}). Cancel/void it and create a replacement entry.");
                                }
                            } else {
                                $incoming = $immutableField === 'expense_date'
                                    ? Carbon::parse($validated[$immutableField])->toDateString()
                                    : (string) ($validated[$immutableField] ?? '');
                                $current = $immutableField === 'expense_date'
                                    ? $expense->expense_date?->toDateString()
                                    : (string) ($expense->{$immutableField} ?? '');
                                if ($incoming !== (string) $current) {
                                    throw new InvalidArgumentException("Cannot alter '{$immutableField}' of a posted expense ({$expense->expense_number}). Cancel/void it and create a replacement entry.");
                                }
                            }
                        }
                    }

                    if (isset($validated['status']) && $validated['status'] === 'draft') {
                        throw new InvalidArgumentException("Posted expense {$expense->expense_number} cannot revert back to draft.");
                    }
                }

                $targetStatus = $validated['status'] ?? $expense->status;

                if ($targetStatus === 'cancelled') {
                    $reason = trim((string) ($validated['cancellation_reason'] ?? 'Expense cancelled by administrator'));
                    $revDate = $validated['reversal_date'] ?? null;
                    $revEntry = $this->reverseActiveExpenseEntries($expense, $reason, $request->user()?->id, $revDate);
                    $validated['cancelled_at'] = now();
                    $validated['cancelled_by_user_id'] = $request->user()?->id;
                    $validated['cancellation_reason'] = $reason;
                    if ($revEntry) {
                        $validated['reversal_journal_entry_id'] = $revEntry->id;
                    }
                } else {
                    $effectiveDate = $validated['expense_date'] ?? $expense->expense_date;
                    PeriodLockGuard::assertOpen($effectiveDate);

                    if (!$isPosted) {
                        $catId = (int) ($validated['expense_category_id'] ?? $expense->expense_category_id);
                        $cat = ExpenseCategory::with('chartOfAccount')->findOrFail($catId);
                        if (!$cat->is_active) {
                            throw new InvalidArgumentException("Expense category '{$cat->name}' is inactive.");
                        }
                        if ($cat->chartOfAccount && $cat->chartOfAccount->account_type !== 'expense') {
                            throw new InvalidArgumentException("Category '{$cat->name}' is linked to a non-expense account.");
                        }

                        if (array_key_exists('bank_account_id', $validated) || $targetStatus !== 'draft') {
                            $bankIdInput = array_key_exists('bank_account_id', $validated)
                                ? ($validated['bank_account_id'] ? (int) $validated['bank_account_id'] : null)
                                : $expense->bank_account_id;
                            $methodInput = $validated['payment_method'] ?? $expense->payment_method;
                            $validated['bank_account_id'] = $this->resolveAndValidateBankAccountId(
                                $bankIdInput,
                                $methodInput,
                                $targetStatus !== 'draft'
                            );
                        }
                    }
                }

                unset($validated['reversal_date']);
                $expense->update($validated);

                if (!in_array($expense->status, ['draft', 'cancelled'], true) && !$expense->isPostedToLedger()) {
                    AccountingService::postExpense($expense);
                }

                AuditLog::log(
                    $request->user(),
                    $targetStatus === 'cancelled' ? 'expense.cancelled' : 'expense.updated',
                    'Expense',
                    $expense->id,
                    ($targetStatus === 'cancelled' ? 'Cancelled' : 'Updated') . " operating expense {$expense->expense_number}.",
                    $oldValues,
                    $expense->fresh()->toArray()
                );

                return $expense->fresh([
                    'category.chartOfAccount',
                    'bankAccount.chartOfAccount',
                    'payeeVendor',
                    'journalEntry:id,entry_number,entry_date',
                    'reversalJournalEntry:id,entry_number,entry_date',
                ]);
            });

            return response()->json([
                'message' => "Expense {$expense->expense_number} updated successfully.",
                'expense' => $expense,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'expenses.manage');

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
            'reversal_date' => 'nullable|date',
        ]);

        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? "expense_cancel:{$id}:" . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['expense_id' => $id, ...$validated],
                function () use ($request, $id, $validated) {
                    $expense = DB::transaction(function () use ($request, $id, $validated) {
                        $expense = Expense::where('id', $id)->lockForUpdate()->firstOrFail();
                        if ($expense->status === 'cancelled') {
                            throw new InvalidArgumentException("Expense #{$expense->expense_number} is already cancelled.");
                        }

                        $reason = trim((string) ($validated['reason'] ?? 'Cancelled by administrator'));
                        if ($reason === '') {
                            $reason = 'Cancelled by administrator';
                        }

                        $revEntry = $this->reverseActiveExpenseEntries(
                            $expense,
                            $reason,
                            $request->user()?->id,
                            $validated['reversal_date'] ?? null
                        );

                        $oldValues = $expense->toArray();
                        $expense->update([
                            'status' => 'cancelled',
                            'cancelled_at' => now(),
                            'cancelled_by_user_id' => $request->user()?->id,
                            'cancellation_reason' => $reason,
                            'reversal_journal_entry_id' => $revEntry?->id,
                        ]);

                        AuditLog::log(
                            $request->user(),
                            'expense.cancelled',
                            'Expense',
                            $expense->id,
                            "Cancelled operating expense #{$expense->expense_number} and reversed ledger entries. Reason: {$reason}",
                            $oldValues,
                            $expense->fresh()->toArray()
                        );

                        return $expense->fresh([
                            'category.chartOfAccount',
                            'bankAccount.chartOfAccount',
                            'payeeVendor',
                            'journalEntry:id,entry_number,entry_date',
                            'reversalJournalEntry:id,entry_number,entry_date',
                        ]);
                    });

                    return response()->json([
                        'message' => "Expense #{$expense->expense_number} cancelled and ledger entries reversed.",
                        'expense' => $expense,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function reverseActiveExpenseEntries(Expense $expense, string $reason, ?int $userId, ?string $reversalDate = null): ?JournalEntry
    {
        $entries = JournalEntry::where('reference_type', 'Expense')
            ->where('reference_id', $expense->id)
            ->where('status', 'posted')
            ->where('is_reversed', false)
            ->lockForUpdate()
            ->get();

        $lastReversal = null;
        foreach ($entries as $entry) {
            $lastReversal = AccountingService::reverseJournalEntry($entry, $reason, $userId, $reversalDate);
        }

        return $lastReversal;
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'expenses.manage');

        try {
            DB::transaction(function () use ($request, $id) {
                $expense = Expense::where('id', $id)->lockForUpdate()->firstOrFail();
                if (!$expense->canBeHardDeleted()) {
                    throw new InvalidArgumentException(
                        "Expense #{$expense->expense_number} is posted to the general ledger and cannot be deleted. Cancel/void it to create a reversing journal entry."
                    );
                }
                $expNumber = $expense->expense_number;
                $expense->delete();

                AuditLog::log(
                    $request->user(),
                    'expense.deleted',
                    'Expense',
                    $id,
                    "Deleted unposted draft expense record #{$expNumber}."
                );
            });

            return response()->json(['message' => 'Draft expense deleted successfully.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'expenses.manage');

        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:expenses,id',
        ]);

        try {
            $count = DB::transaction(function () use ($request, $validated) {
                $expenses = Expense::whereIn('id', $validated['ids'])->lockForUpdate()->get();
                foreach ($expenses as $expense) {
                    if (!$expense->canBeHardDeleted()) {
                        throw new InvalidArgumentException(
                            "Expense #{$expense->expense_number} is posted to the general ledger and cannot be deleted. Cancel/void posted expenses instead."
                        );
                    }
                }

                $ids = $expenses->pluck('id')->all();
                foreach ($expenses as $expense) {
                    $expense->delete();
                }

                AuditLog::log(
                    $request->user(),
                    'expense.bulk_deleted',
                    'Expense',
                    null,
                    "Bulk deleted " . count($ids) . " unposted draft expense records.",
                    null,
                    ['deleted_ids' => $ids]
                );

                return count($ids);
            });

            return response()->json([
                'message' => "Successfully deleted {$count} draft expense record(s).",
                'deleted_count' => $count,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function categories(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'expenses.view', 'expenses.manage');

        $categories = ExpenseCategory::with('chartOfAccount:id,account_code,account_name,account_type')
            ->withCount('expenses')
            ->orderBy('id')
            ->get();

        // Seed standard default categories with explicit verified COAs if empty
        if ($categories->isEmpty()) {
            $coaIds = ChartOfAccount::where('account_type', 'expense')->pluck('id', 'account_code');
            $defaults = [
                ['name' => 'Marketing & Advertising', 'code' => 'MKT', 'coa' => '6030', 'description' => 'Meta/Google ads, influencer marketing, design fees'],
                ['name' => 'Salaries & Staff Compensation', 'code' => 'SAL', 'coa' => '6020', 'description' => 'Wages, overtime, bonuses, staff benefits'],
                ['name' => 'Rent & Facility Lease', 'code' => 'RNT', 'coa' => '6010', 'description' => 'Retail shop, studio showroom, and warehouse lease'],
                ['name' => 'Utilities & Connectivity', 'code' => 'UTL', 'coa' => '6050', 'description' => 'Electricity, high-speed fiber internet, water'],
                ['name' => 'Software & Subscriptions', 'code' => 'SFT', 'coa' => '6060', 'description' => 'SaaS licenses, cloud servers, AI subscriptions'],
                ['name' => 'Packaging & Shipping Supplies', 'code' => 'PKG', 'coa' => '6040', 'description' => 'Boxes, anti-static wraps, thermal labels'],
                ['name' => 'Payment Gateway & Bank Fees', 'code' => 'BNK', 'coa' => '6070', 'description' => 'Merchant processing percentages, wire transfer fees'],
                ['name' => 'Maintenance & Repairs', 'code' => 'MNT', 'coa' => '6090', 'description' => 'Studio hardware maintenance, equipment repairs'],
                ['name' => 'Office & General Supplies', 'code' => 'OFC', 'coa' => '6090', 'description' => 'Stationery, refreshments, sanitization supplies'],
            ];

            foreach ($defaults as $def) {
                ExpenseCategory::create([
                    'name' => $def['name'],
                    'code' => $def['code'],
                    'chart_of_account_id' => $coaIds[$def['coa']] ?? null,
                    'description' => $def['description'],
                ]);
            }

            $categories = ExpenseCategory::with('chartOfAccount:id,account_code,account_name,account_type')
                ->withCount('expenses')
                ->orderBy('id')
                ->get();
        }

        return response()->json($categories);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'expenses.manage');

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:20|unique:expense_categories,code',
            'chart_of_account_id' => 'nullable|integer|exists:chart_of_accounts,id',
            'description' => 'nullable|string|max:1000',
        ]);

        try {
            $coaId = $this->resolveCategoryCoaId($validated['chart_of_account_id'] ?? null, $validated['name'], $validated['code']);
            $category = ExpenseCategory::create([
                'name' => $validated['name'],
                'code' => strtoupper(trim($validated['code'])),
                'chart_of_account_id' => $coaId,
                'description' => $validated['description'] ?? null,
            ]);

            AuditLog::log(
                $request->user(),
                'expense_category.created',
                'ExpenseCategory',
                $category->id,
                "Created expense category '{$category->name}' ({$category->code}) mapped to COA ID #{$coaId}."
            );

            return response()->json([
                'message' => 'Expense category created successfully.',
                'category' => $category->load('chartOfAccount:id,account_code,account_name,account_type'),
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function updateCategory(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'expenses.manage');

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'chart_of_account_id' => 'sometimes|required|integer|exists:chart_of_accounts,id',
            'description' => 'nullable|string|max:1000',
            'is_active' => 'sometimes|boolean',
        ]);

        try {
            $category = DB::transaction(function () use ($request, $id, $validated) {
                $category = ExpenseCategory::where('id', $id)->lockForUpdate()->firstOrFail();
                $oldValues = $category->toArray();

                if (isset($validated['chart_of_account_id'])) {
                    $validated['chart_of_account_id'] = $this->resolveCategoryCoaId((int) $validated['chart_of_account_id']);
                }

                $category->update($validated);

                AuditLog::log(
                    $request->user(),
                    'expense_category.updated',
                    'ExpenseCategory',
                    $category->id,
                    "Updated expense category '{$category->name}' ({$category->code}).",
                    $oldValues,
                    $category->fresh()->toArray()
                );

                return $category->fresh(['chartOfAccount:id,account_code,account_name,account_type']);
            });

            return response()->json([
                'message' => 'Expense category updated successfully.',
                'category' => $category,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function resolveCategoryCoaId(?int $requestedCoaId, string $fallbackName = '', string $fallbackCode = ''): ?int
    {
        if ($requestedCoaId !== null) {
            $coa = ChartOfAccount::findOrFail($requestedCoaId);
            if ($coa->account_type !== 'expense') {
                throw new InvalidArgumentException("Selected account [{$coa->account_code}] {$coa->account_name} is not an Expense account.");
            }
            if (!$coa->is_active) {
                throw new InvalidArgumentException("Selected account [{$coa->account_code}] {$coa->account_name} is inactive.");
            }
            return $coa->id;
        }

        // Clean fallback for legacy scripts omitting chart_of_account_id
        $tempExpense = new Expense(['title' => $fallbackName]);
        $tempCat = new ExpenseCategory(['name' => $fallbackName, 'code' => $fallbackCode]);
        $tempExpense->setRelation('category', $tempCat);

        $lower = strtolower($fallbackName . ' ' . $fallbackCode);
        $code = '6090';
        if (str_contains($lower, 'rent') || str_contains($lower, 'facility') || str_contains($lower, 'lease')) {
            $code = '6010';
        } elseif (str_contains($lower, 'salar') || str_contains($lower, 'wage') || str_contains($lower, 'payroll')) {
            $code = '6020';
        } elseif (str_contains($lower, 'market') || str_contains($lower, 'advert') || str_contains($lower, 'promo')) {
            $code = '6030';
        } elseif (str_contains($lower, 'courier') || str_contains($lower, 'ship') || str_contains($lower, 'packag')) {
            $code = '6040';
        } elseif (str_contains($lower, 'utilit') || str_contains($lower, 'electric') || str_contains($lower, 'internet')) {
            $code = '6050';
        } elseif (str_contains($lower, 'soft') || str_contains($lower, 'cloud') || str_contains($lower, 'saas')) {
            $code = '6060';
        } elseif (str_contains($lower, 'fee') || str_contains($lower, 'gateway') || str_contains($lower, 'bank')) {
            $code = '6070';
        }

        return ChartOfAccount::where('account_code', $code)->where('account_type', 'expense')->value('id')
            ?: ChartOfAccount::where('account_code', '6090')->value('id');
    }

    private function resolveAndValidateBankAccountId(?int $bankAccountId, string $paymentMethod, bool $autoResolveDefault): ?int
    {
        if ($bankAccountId !== null) {
            $bank = BankAccount::where('id', $bankAccountId)->lockForUpdate()->firstOrFail();
            if (!$bank->is_active) {
                throw new InvalidArgumentException("Bank/Cash account '{$bank->account_name}' is inactive.");
            }
            return $bank->id;
        }

        if (!$autoResolveDefault) {
            return null;
        }

        $method = strtolower($paymentMethod);
        $targetType = $method === 'cash'
            ? 'cash'
            : (in_array($method, ['bkash', 'nagad', 'mfs', 'mobile_money'], true) ? 'mfs' : 'bank');

        return BankAccount::where('is_active', true)
            ->where('account_type', $targetType)
            ->orderBy('id')
            ->value('id');
    }
}
