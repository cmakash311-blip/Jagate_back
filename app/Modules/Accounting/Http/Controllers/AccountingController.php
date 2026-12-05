<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\AccountingAccount;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\SocietyExpense;
use App\Modules\Accounting\Models\Vendor;
use App\Modules\Accounting\Services\AccountingService;
use App\Modules\Platform\Models\Society;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class AccountingController extends Controller
{
    public function __construct(
        private readonly AccountingService $accounting,
    ) {}

    public function accounts(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $this->accounting->ensureDefaultChart($society);

        $accounts = AccountingAccount::query()->orderBy('code')->get();

        return ApiResponse::success(['accounts' => $accounts]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'max:20',
                Rule::unique('accounting_accounts', 'code')->where('society_id', $society->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'account_type' => ['required', Rule::in(['asset', 'liability', 'equity', 'income', 'expense'])],
            'opening_balance' => ['nullable', 'numeric', 'min:-100000000', 'max:100000000'],
        ]);

        $rawOpening = (string) ($validated['opening_balance'] ?? '0');
        $negative = str_starts_with($rawOpening, '-');
        $paise = Money::toPaise(ltrim($rawOpening, '-'));
        if ($negative) {
            $paise = -$paise;
        }

        $account = AccountingAccount::create([
            'society_id' => $society->id,
            'code' => strtoupper(trim($validated['code'])),
            'name' => trim($validated['name']),
            'account_type' => $validated['account_type'],
            'opening_balance_paise' => $paise,
            'is_system' => false,
            'is_active' => true,
        ]);

        return ApiResponse::created($account, 'Ledger account created.');
    }

    public function journals(Request $request): JsonResponse
    {
        $query = JournalEntry::query()
            ->with(['lines.account:id,code,name,account_type', 'createdBy:id,name'])
            ->orderByDesc('entry_date')
            ->orderByDesc('id');

        if ($request->filled('voucher_type')) {
            $query->where('voucher_type', (string) $request->input('voucher_type'));
        }

        return ApiResponse::success(['journals' => $query->limit(100)->get()]);
    }

    public function storeJournal(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'voucher_type' => ['sometimes', Rule::in(['journal', 'payment', 'receipt', 'contra', 'expense'])],
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'narration' => ['required', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', 'integer', Rule::exists('accounting_accounts', 'id')->where('society_id', $society->id)],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'lines.*.line_memo' => ['nullable', 'string', 'max:250'],
        ]);

        $lines = collect($validated['lines'])->map(fn (array $line): array => [
            'account_id' => (int) $line['account_id'],
            'debit_paise' => Money::toPaise((string) ($line['debit'] ?? '0')),
            'credit_paise' => Money::toPaise((string) ($line['credit'] ?? '0')),
            'line_memo' => $line['line_memo'] ?? null,
        ])->all();

        try {
            $entry = $this->accounting->postBalancedEntry($society, [
                'voucher_type' => $validated['voucher_type'] ?? 'journal',
                'entry_date' => $validated['entry_date'],
                'narration' => $validated['narration'],
                'lines' => $lines,
            ], $request->user()?->id);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422, 'UNBALANCED_JOURNAL_ENTRY');
        }

        return ApiResponse::created($entry, 'Journal entry posted.');
    }

    public function reverseJournal(Request $request, JournalEntry $entry): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if ($entry->status === 'reversed') {
            return ApiResponse::error('Journal entry is already reversed.', 422, 'ALREADY_REVERSED');
        }

        $entry->load('lines');
        $reversedLines = $entry->lines->map(fn ($line): array => [
            'account_id' => $line->account_id,
            'debit_paise' => $line->credit_paise,
            'credit_paise' => $line->debit_paise,
            'line_memo' => 'Reversal of '.$entry->voucher_number,
        ])->all();

        $reversal = $this->accounting->postBalancedEntry($society, [
            'voucher_type' => $entry->voucher_type,
            'entry_date' => now()->toDateString(),
            'narration' => 'Reversal: '.$entry->narration,
            'reference_type' => 'journal_reversal',
            'reference_id' => $entry->id,
            'lines' => $reversedLines,
        ], $request->user()?->id);

        $entry->update(['status' => 'reversed', 'reversed_entry_id' => $reversal->id]);

        return ApiResponse::success([
            'original' => $entry->fresh(),
            'reversal' => $reversal,
        ], 'Journal entry reversed.');
    }

    public function expenses(Request $request): JsonResponse
    {
        $query = SocietyExpense::query()
            ->with(['vendor:id,name,vendor_code,tds_rate_bps', 'expenseAccount:id,code,name', 'paymentAccount:id,code,name'])
            ->orderByDesc('expense_date')
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return ApiResponse::success(['expenses' => $query->limit(100)->get()]);
    }

    public function storeExpense(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'integer', Rule::exists('vendors', 'id')->where('society_id', $society->id)],
            'expense_account_id' => ['required', 'integer', Rule::exists('accounting_accounts', 'id')->where('society_id', $society->id)],
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'bill_number' => ['nullable', 'string', 'max:60'],
            'description' => ['required', 'string', 'max:400'],
            'base_amount' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'gst_rate_bps' => ['nullable', 'integer', 'min:0', 'max:2800'],
            'apply_vendor_tds' => ['sometimes', 'boolean'],
        ]);

        $basePaise = Money::toPaise((string) $validated['base_amount']);
        $gstPaise = Money::calculateTaxPaise($basePaise, (int) ($validated['gst_rate_bps'] ?? 0));

        $tdsPaise = 0;
        if (! empty($validated['vendor_id']) && ($validated['apply_vendor_tds'] ?? true)) {
            $vendor = Vendor::query()->find($validated['vendor_id']);
            if ($vendor !== null && $vendor->tds_rate_bps > 0) {
                $tdsPaise = Money::calculateTaxPaise($basePaise, $vendor->tds_rate_bps);
            }
        }

        $netPayablePaise = $basePaise + $gstPaise - $tdsPaise;
        $seq = SocietyExpense::query()->count() + 1;
        $expenseNo = sprintf('EXP-%s-%05d', strtoupper($society->code), $seq);

        $expense = SocietyExpense::create([
            'society_id' => $society->id,
            'vendor_id' => $validated['vendor_id'] ?? null,
            'expense_account_id' => $validated['expense_account_id'],
            'expense_number' => $expenseNo,
            'expense_date' => $validated['expense_date'],
            'bill_number' => $validated['bill_number'] ?? null,
            'description' => $validated['description'],
            'base_amount_paise' => $basePaise,
            'gst_paise' => $gstPaise,
            'tds_paise' => $tdsPaise,
            'net_payable_paise' => $netPayablePaise,
            'status' => 'pending',
            'submitted_by_user_id' => $request->user()?->id,
        ]);

        return ApiResponse::created($expense->load(['vendor:id,name,vendor_code', 'expenseAccount:id,code,name']), 'Expense bill logged.');
    }

    public function payExpense(Request $request, SocietyExpense $expense): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $this->accounting->ensureDefaultChart($society);

        if ($expense->status === 'paid') {
            return ApiResponse::error('Expense has already been paid.', 422, 'ALREADY_PAID');
        }

        $validated = $request->validate([
            'payment_account_id' => ['required', 'integer', Rule::exists('accounting_accounts', 'id')->where('society_id', $society->id)],
        ]);

        $result = DB::transaction(function () use ($request, $society, $expense, $validated): JsonResponse|SocietyExpense {
            $locked = SocietyExpense::query()->lockForUpdate()->findOrFail($expense->id);
            if ($locked->status === 'paid') {
                return ApiResponse::error('Expense has already been paid.', 422, 'ALREADY_PAID');
            }

            $grossPaise = $locked->base_amount_paise + $locked->gst_paise;
            $lines = [
                [
                    'account_id' => $locked->expense_account_id,
                    'debit_paise' => $grossPaise,
                    'credit_paise' => 0,
                    'line_memo' => $locked->expense_number,
                ],
                [
                    'account_id' => (int) $validated['payment_account_id'],
                    'debit_paise' => 0,
                    'credit_paise' => $locked->net_payable_paise,
                    'line_memo' => 'Settlement for '.$locked->expense_number,
                ],
            ];

            if ($locked->tds_paise > 0) {
                $tdsAcc = AccountingAccount::query()->where('code', '2100')->first();
                if ($tdsAcc === null) {
                    return ApiResponse::error('TDS Payable ledger account (2100) missing.', 422, 'MISSING_TDS_ACCOUNT');
                }
                $lines[] = [
                    'account_id' => $tdsAcc->id,
                    'debit_paise' => 0,
                    'credit_paise' => $locked->tds_paise,
                    'line_memo' => 'TDS withheld on '.$locked->expense_number,
                ];
            }

            $entry = $this->accounting->postBalancedEntry($society, [
                'voucher_type' => 'expense',
                'entry_date' => now()->toDateString(),
                'narration' => 'Expense settlement: '.$locked->description,
                'reference_type' => 'society_expense',
                'reference_id' => $locked->id,
                'lines' => $lines,
            ], $request->user()?->id);

            $locked->update([
                'payment_account_id' => $validated['payment_account_id'],
                'journal_entry_id' => $entry->id,
                'approved_by_user_id' => $request->user()?->id,
                'status' => 'paid',
                'paid_at' => now(),
            ]);

            return $locked->fresh(['vendor:id,name,vendor_code', 'journalEntry.lines.account:id,code,name']);
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return ApiResponse::success($result, 'Expense approved, settled, and posted to GL.');
    }

    public function reports(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $fromDate = $request->filled('from_date') ? (string) $request->input('from_date') : null;
        $toDate = $request->filled('to_date') ? (string) $request->input('to_date') : null;

        return ApiResponse::success($this->accounting->buildReports($society, $fromDate, $toDate));
    }
}
