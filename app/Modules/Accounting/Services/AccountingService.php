<?php

namespace App\Modules\Accounting\Services;

use App\Core\Support\Money;
use App\Modules\Accounting\Models\AccountingAccount;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalEntryLine;
use App\Modules\Platform\Models\Society;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AccountingService
{
    private const DEFAULT_ACCOUNTS = [
        ['code' => '1000', 'name' => 'Cash in Hand', 'account_type' => 'asset'],
        ['code' => '1010', 'name' => 'Society Bank Account', 'account_type' => 'asset'],
        ['code' => '1100', 'name' => 'Maintenance Receivables', 'account_type' => 'asset'],
        ['code' => '2000', 'name' => 'Vendor Accounts Payable', 'account_type' => 'liability'],
        ['code' => '2100', 'name' => 'TDS Payable (Sec 194C/194J)', 'account_type' => 'liability'],
        ['code' => '3000', 'name' => 'Society Corpus Fund', 'account_type' => 'equity'],
        ['code' => '4000', 'name' => 'Maintenance Charges Income', 'account_type' => 'income'],
        ['code' => '4100', 'name' => 'Amenity & Parking Income', 'account_type' => 'income'],
        ['code' => '5000', 'name' => 'Repairs & Maintenance Expense', 'account_type' => 'expense'],
        ['code' => '5100', 'name' => 'Housekeeping & Security Expense', 'account_type' => 'expense'],
        ['code' => '5200', 'name' => 'Utilities & Generator Fuel', 'account_type' => 'expense'],
    ];

    public function ensureDefaultChart(Society $society): void
    {
        if (AccountingAccount::query()->exists()) {
            return;
        }

        foreach (self::DEFAULT_ACCOUNTS as $row) {
            AccountingAccount::query()->firstOrCreate(
                ['society_id' => $society->id, 'code' => $row['code']],
                [
                    'name' => $row['name'],
                    'account_type' => $row['account_type'],
                    'opening_balance_paise' => 0,
                    'is_system' => true,
                    'is_active' => true,
                ]
            );
        }
    }

    /**
     * @param  array{
     *     voucher_type?: string,
     *     entry_date: string,
     *     narration: string,
     *     reference_type?: string|null,
     *     reference_id?: int|null,
     *     lines: array<int, array{account_id: int, debit_paise: int, credit_paise: int, line_memo?: string|null}>
     * }  $payload
     */
    public function postBalancedEntry(Society $society, array $payload, ?int $userId): JournalEntry
    {
        $lines = $payload['lines'] ?? [];
        if (count($lines) < 2) {
            throw new InvalidArgumentException('At least two journal lines are required for double-entry accounting.');
        }

        $totalDebit = 0;
        $totalCredit = 0;
        $normalizedLines = [];

        foreach ($lines as $line) {
            $debit = (int) ($line['debit_paise'] ?? 0);
            $credit = (int) ($line['credit_paise'] ?? 0);

            if ($debit < 0 || $credit < 0 || ($debit > 0 && $credit > 0) || ($debit === 0 && $credit === 0)) {
                throw new InvalidArgumentException('Each journal line must contain either a positive debit or a positive credit amount.');
            }

            $totalDebit += $debit;
            $totalCredit += $credit;
            $normalizedLines[] = [
                'account_id' => (int) $line['account_id'],
                'debit_paise' => $debit,
                'credit_paise' => $credit,
                'line_memo' => $line['line_memo'] ?? null,
            ];
        }

        if ($totalDebit <= 0 || $totalDebit !== $totalCredit) {
            throw new InvalidArgumentException('Unbalanced journal entry: total debits must equal total credits.');
        }

        return DB::transaction(function () use ($society, $payload, $userId, $totalDebit, $totalCredit, $normalizedLines): JournalEntry {
            $accountIds = collect($normalizedLines)->pluck('account_id')->unique()->values();
            $validCount = AccountingAccount::query()
                ->whereIn('id', $accountIds)
                ->where('is_active', true)
                ->count();

            if ($validCount !== $accountIds->count()) {
                throw new InvalidArgumentException('One or more ledger accounts do not belong to the active society or are inactive.');
            }

            $seq = JournalEntry::query()->lockForUpdate()->count() + 1;
            $voucherNumber = sprintf('JV-%s-%05d', strtoupper($society->code), $seq);

            $entry = JournalEntry::create([
                'society_id' => $society->id,
                'voucher_number' => $voucherNumber,
                'voucher_type' => $payload['voucher_type'] ?? 'journal',
                'entry_date' => $payload['entry_date'],
                'narration' => $payload['narration'],
                'reference_type' => $payload['reference_type'] ?? null,
                'reference_id' => $payload['reference_id'] ?? null,
                'total_debit_paise' => $totalDebit,
                'total_credit_paise' => $totalCredit,
                'status' => 'posted',
                'created_by_user_id' => $userId,
            ]);

            foreach ($normalizedLines as $line) {
                JournalEntryLine::create([
                    'society_id' => $society->id,
                    'journal_entry_id' => $entry->id,
                    'account_id' => $line['account_id'],
                    'debit_paise' => $line['debit_paise'],
                    'credit_paise' => $line['credit_paise'],
                    'line_memo' => $line['line_memo'],
                ]);
            }

            return $entry->load('lines.account:id,code,name,account_type');
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function buildReports(Society $society, ?string $fromDate = null, ?string $toDate = null): array
    {
        $this->ensureDefaultChart($society);
        $accounts = AccountingAccount::query()->orderBy('code')->get();

        $lineQuery = JournalEntryLine::query()
            ->selectRaw('account_id, SUM(debit_paise) as sum_debit, SUM(credit_paise) as sum_credit')
            ->whereHas('entry', function ($q) use ($fromDate, $toDate): void {
                $q->where('status', 'posted');
                if ($fromDate !== null) {
                    $q->whereDate('entry_date', '>=', $fromDate);
                }
                if ($toDate !== null) {
                    $q->whereDate('entry_date', '<=', $toDate);
                }
            })
            ->groupBy('account_id')
            ->get()
            ->keyBy('account_id');

        $trialRows = [];
        $totalTrialDebit = 0;
        $totalTrialCredit = 0;
        $incomePaise = 0;
        $expensePaise = 0;
        $assetsPaise = 0;
        $liabilitiesPaise = 0;
        $equityPaise = 0;

        foreach ($accounts as $acc) {
            $agg = $lineQuery->get($acc->id);
            $debit = (int) ($agg->sum_debit ?? 0);
            $credit = (int) ($agg->sum_credit ?? 0);
            $opening = (int) $acc->opening_balance_paise;

            $isDebitNormal = in_array($acc->account_type, ['asset', 'expense'], true);
            $netSigned = $isDebitNormal
                ? ($opening + $debit - $credit)
                : ($opening + $credit - $debit);

            $trialDebit = $isDebitNormal && $netSigned >= 0 ? $netSigned : (!$isDebitNormal && $netSigned < 0 ? abs($netSigned) : 0);
            $trialCredit = !$isDebitNormal && $netSigned >= 0 ? $netSigned : ($isDebitNormal && $netSigned < 0 ? abs($netSigned) : 0);

            $totalTrialDebit += $trialDebit;
            $totalTrialCredit += $trialCredit;

            if ($acc->account_type === 'income') {
                $incomePaise += $netSigned;
            } elseif ($acc->account_type === 'expense') {
                $expensePaise += $netSigned;
            } elseif ($acc->account_type === 'asset') {
                $assetsPaise += $netSigned;
            } elseif ($acc->account_type === 'liability') {
                $liabilitiesPaise += $netSigned;
            } elseif ($acc->account_type === 'equity') {
                $equityPaise += $netSigned;
            }

            $trialRows[] = [
                'account_id' => $acc->id,
                'code' => $acc->code,
                'name' => $acc->name,
                'account_type' => $acc->account_type,
                'debit_paise' => $debit,
                'credit_paise' => $credit,
                'closing_balance_paise' => $netSigned,
                'closing_balance_inr' => Money::toRupeesString($netSigned),
            ];
        }

        $surplusPaise = $incomePaise - $expensePaise;

        return [
            'trial_balance' => [
                'accounts' => $trialRows,
                'total_debit_paise' => $totalTrialDebit,
                'total_credit_paise' => $totalTrialCredit,
                'is_balanced' => $totalTrialDebit === $totalTrialCredit,
            ],
            'profit_and_loss' => [
                'total_income_paise' => $incomePaise,
                'total_income_inr' => Money::toRupeesString($incomePaise),
                'total_expense_paise' => $expensePaise,
                'total_expense_inr' => Money::toRupeesString($expensePaise),
                'surplus_paise' => $surplusPaise,
                'surplus_inr' => Money::toRupeesString($surplusPaise),
            ],
            'balance_sheet' => [
                'total_assets_paise' => $assetsPaise,
                'total_assets_inr' => Money::toRupeesString($assetsPaise),
                'total_liabilities_paise' => $liabilitiesPaise,
                'total_liabilities_inr' => Money::toRupeesString($liabilitiesPaise),
                'total_equity_plus_surplus_paise' => $equityPaise + $surplusPaise,
                'total_equity_plus_surplus_inr' => Money::toRupeesString($equityPaise + $surplusPaise),
            ],
        ];
    }
}
