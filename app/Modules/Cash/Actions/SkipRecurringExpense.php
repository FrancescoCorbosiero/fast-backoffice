<?php

declare(strict_types=1);

namespace App\Modules\Cash\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Cash\Data\RecurringExpenseData;
use App\Modules\Cash\Models\RecurringExpense;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * An occurrence nobody will pay: no money moves, and the next one is due.
 * UndoRecurringExpensePayment reopens it.
 */
final readonly class SkipRecurringExpense
{
    public function __construct(
        private ConnectionInterface $db,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @throws ValidationException when $dueOn isn't the occurrence that is due
     */
    public function skip(int $expenseId, CarbonImmutable $dueOn): RecurringExpenseData
    {
        return $this->db->transaction(function () use ($expenseId, $dueOn): RecurringExpenseData {
            $expense = RecurringExpense::query()->lockForUpdate()->findOrFail($expenseId);
            $expense->assertDue($dueOn);

            $expense->forceFill(['next_due_on' => $expense->dueDateAfter($dueOn)->toDateString(), 'held_due_on' => null])->save();
            $this->audit->record('cash.recurring_expense.skipped', $expense->reference(), ['name' => $expense->name, 'due_on' => $dueOn->toDateString()]);

            return $expense->toData();
        });
    }
}
