<?php

declare(strict_types=1);

namespace App\Modules\Cash\Actions;

use App\Kernel\Reference;
use App\Modules\Cash\Data\RecurringExpenseData;
use App\Modules\Cash\Models\Movement;
use App\Modules\Cash\Models\RecurringExpense;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * Takes back the latest occurrence logged by mistake: its movement goes and
 * the occurrence is due again. Only the latest, so the schedule never has a
 * hole; going further back means undoing one at a time.
 */
final readonly class UndoRecurringExpensePayment
{
    public function __construct(
        private ConnectionInterface $db,
        private DeleteMovement $deleteMovement,
    ) {}

    /**
     * @throws ValidationException
     */
    public function undo(int $expenseId, CarbonImmutable $dueOn): RecurringExpenseData
    {
        return $this->db->transaction(function () use ($expenseId, $dueOn): RecurringExpenseData {
            $expense = RecurringExpense::query()->lockForUpdate()->findOrFail($expenseId);
            $last = $expense->lastPayment();

            if ($last === null || $last->allocation !== $expense->allocationFor($dueOn)->toString()) {
                throw ValidationException::withMessages(['due_on' => $last === null
                    ? 'Questa spesa non ha pagamenti registrati.'
                    : 'Si annulla solo l\'ultimo pagamento registrato, quello della scadenza '.substr($last->allocation ?? '', -10).'.']);
            }

            $this->deleteMovement->delete($last->id, Reference::fromString($last->allocation));
            $expense->forceFill(['next_due_on' => $dueOn->toDateString()])->save();

            return $expense->toData();
        });
    }
}
