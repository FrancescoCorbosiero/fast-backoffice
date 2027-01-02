<?php

declare(strict_types=1);

namespace App\Modules\Cash\Actions;

use App\Kernel\Money\Money;
use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Data\MovementInput;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Models\Movement;
use App\Modules\Cash\Models\RecurringExpense;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * "Log occurrence": records the movement for the occurrence that is due
 * and moves the due date to the next one. Idempotent per occurrence: the
 * movement is allocated to (expense, due date), and logging the same
 * occurrence again returns the movement already recorded.
 */
final readonly class LogRecurringExpense
{
    public function __construct(
        private ConnectionInterface $db,
        private RecordMovement $recordMovement,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @param  ?CarbonImmutable  $paidOn  when the money left; the due date by default
     * @param  ?int  $accountId  the account it left from; the expense's own by default
     * @param  ?Money  $amount  what was really paid, for this occurrence only; the expense's amount by default
     * @param  ?CarbonImmutable  $expectedDueOn  the occurrence the caller means, refused when another one is due
     * @param  bool  $automatic  logged by the daily job, nobody confirmed it
     *
     * @throws ValidationException
     */
    public function log(int $expenseId, ?CarbonImmutable $paidOn = null, ?int $accountId = null, ?Money $amount = null, ?CarbonImmutable $expectedDueOn = null, bool $automatic = false): MovementData
    {
        return $this->db->transaction(function () use ($expenseId, $paidOn, $accountId, $amount, $expectedDueOn, $automatic): MovementData {
            $expense = RecurringExpense::query()->lockForUpdate()->findOrFail($expenseId);
            if ($expectedDueOn !== null) {
                $expense->assertDue($expectedDueOn);
            }
            $dueOn = $expense->next_due_on;
            $allocation = $expense->allocationFor($dueOn);

            $existing = Movement::query()->where('allocation', $allocation->toString())->first();

            if ($existing !== null) {
                return $existing->toData();
            }

            $accountId ??= $expense->account_id;

            if ($accountId === null) {
                throw ValidationException::withMessages(['account_id' => 'Scegli il conto da cui è uscito il pagamento.']);
            }

            $movement = $this->recordMovement->record(new MovementInput(
                accountId: $accountId,
                direction: Direction::Out,
                amount: $amount ?? $expense->amount(),
                occurredOn: $paidOn ?? $dueOn,
                description: $expense->name.' ('.$dueOn->isoFormat('MMM YYYY').')',
                categoryId: $expense->category_id,
                contactId: $expense->contact_id,
                allocation: $allocation,
                isPersonal: $expense->is_personal,
            ));

            $expense->forceFill(['next_due_on' => $expense->dueDateAfter($dueOn)->toDateString(), 'held_due_on' => null])->save();
            $this->audit->record('cash.recurring_expense.paid', $expense->reference(), [
                'name' => $expense->name,
                'due_on' => $dueOn->toDateString(),
                'paid_on' => $movement->occurredOn->toDateString(),
                'amount' => $movement->amount->toDecimalString(),
                'automatic' => $automatic,
            ]);

            return $movement;
        });
    }
}
