<?php

declare(strict_types=1);

namespace App\Modules\Cash\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Cash\Data\RecurringExpenseData;
use App\Modules\Cash\Models\Movement;
use App\Modules\Cash\Models\RecurringExpense;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * Reopens the latest occurrence paid or skipped by mistake: its movement, if
 * any, goes and the occurrence is due again, held so the daily job doesn't
 * log it back. Only the latest, so the schedule never has a hole; going
 * further back means undoing one at a time.
 */
final readonly class UndoRecurringExpensePayment
{
    public function __construct(
        private ConnectionInterface $db,
        private DeleteMovement $deleteMovement,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function undo(int $expenseId, CarbonImmutable $dueOn): RecurringExpenseData
    {
        return $this->db->transaction(function () use ($expenseId, $dueOn): RecurringExpenseData {
            $expense = RecurringExpense::query()->lockForUpdate()->findOrFail($expenseId);
            $last = $expense->lastClosedDueDate();

            if ($last === null || ! $last->equalTo($dueOn)) {
                throw ValidationException::withMessages(['due_on' => $last === null
                    ? 'Questa spesa non ha pagamenti registrati né scadenze saltate.'
                    : "Si riapre solo l'ultima scadenza chiusa, quella del {$last->toDateString()}."]);
            }

            $allocation = $expense->allocationFor($dueOn);
            $payment = Movement::query()->where('allocation', $allocation->toString())->first();
            if ($payment !== null) {
                $this->deleteMovement->delete($payment->id, $allocation);
            }
            $expense->forceFill(['next_due_on' => $dueOn->toDateString(), 'held_due_on' => $dueOn->toDateString()])->save();
            $this->audit->record('cash.recurring_expense.reopened', $expense->reference(), ['name' => $expense->name, 'due_on' => $dueOn->toDateString()]);

            return $expense->toData();
        });
    }
}
