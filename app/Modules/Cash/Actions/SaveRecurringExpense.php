<?php

declare(strict_types=1);

namespace App\Modules\Cash\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Cash\Data\RecurringExpenseData;
use App\Modules\Cash\Data\RecurringExpenseInput;
use App\Modules\Cash\Enums\CategoryKind;
use App\Modules\Cash\Models\Account;
use App\Modules\Cash\Models\Category;
use App\Modules\Cash\Models\RecurringExpense;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * Puts a standing cost on a schedule, or corrects one. It is never deleted:
 * it is switched off. Once an occurrence is paid or skipped the frequency and the first
 * date are fixed, because the payments already logged follow them.
 */
final readonly class SaveRecurringExpense
{
    public function __construct(
        private ConnectionInterface $db,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function save(RecurringExpenseInput $input, ?int $expenseId = null): RecurringExpenseData
    {
        return $this->db->transaction(function () use ($input, $expenseId): RecurringExpenseData {
            $expense = $expenseId === null ? new RecurringExpense : RecurringExpense::query()->lockForUpdate()->findOrFail($expenseId);
            self::validate($input, $expense);
            $amountBefore = $expense->exists ? $expense->amount()->toDecimalString() : null;

            $expense->fill([
                'name' => $input->name,
                'amount_cents' => $input->amount->cents,
                'currency' => $input->amount->currency,
                'frequency' => $input->frequency,
                'started_on' => $input->startedOn->toDateString(),
                'account_id' => $input->accountId,
                'category_id' => $input->categoryId,
                'contact_id' => $input->contactId,
                'is_active' => $input->isActive,
                'notes' => $input->notes,
                'is_personal' => $input->isPersonal,
                'auto_log' => $input->autoLog,
            ]);
            if (! $expense->exists || $expense->isDirty('started_on')) {
                $expense->next_due_on = $input->startedOn;
            }
            $changed = array_keys($expense->getDirty());
            $expense->save();

            $amount = $input->amount->toDecimalString();
            if ($amountBefore === null) {
                $this->audit->record('cash.recurring_expense.created', $expense->reference(), ['name' => $input->name, 'amount' => $amount, 'frequency' => $input->frequency->value]);
            } elseif ($changed !== []) {
                $this->audit->record('cash.recurring_expense.updated', $expense->reference(), ['name' => $input->name, 'changed' => $changed, 'amount_before' => $amountBefore, 'amount_after' => $amount]);
            }

            return $expense->toData();
        });
    }

    private static function validate(RecurringExpenseInput $input, RecurringExpense $expense): void
    {
        $errors = [];

        if ($input->name === '' || mb_strlen($input->name) > 100) {
            $errors['name'] = 'Dai alla spesa un nome, al massimo di 100 caratteri.';
        }
        if (! $input->amount->isPositive()) {
            $errors['amount'] = 'L\'importo è maggiore di zero.';
        }
        if ($input->accountId !== null && $input->accountId !== $expense->account_id && ! Account::query()->whereKey($input->accountId)->where('is_active', true)->exists()) {
            $errors['account_id'] = 'Scegli un conto attivo.';
        }
        if ($input->categoryId !== null && Category::query()->find($input->categoryId)?->kind !== CategoryKind::Expense) {
            $errors['category_id'] = 'Scegli una categoria di spesa.';
        }
        if ($expense->exists && $expense->lastClosedDueDate() !== null) {
            $fixed = 'Una scadenza è già stata pagata o saltata: frequenza e prima scadenza non cambiano più. Disattiva questa spesa e creane una nuova.';
            if (! $input->startedOn->equalTo($expense->started_on)) {
                $errors['started_on'] = $fixed;
            }
            if ($input->frequency !== $expense->frequency) {
                $errors['frequency'] = $fixed;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
