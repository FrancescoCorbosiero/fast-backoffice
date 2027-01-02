<?php

declare(strict_types=1);

namespace App\Modules\Cash\Actions;

use App\Kernel\Money\Money;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Data\MovementInput;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Models\Movement;
use App\Modules\Cash\Models\RecurringExpense;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * What really left the account for an occurrence already logged: a bill that
 * came to a different amount, another day, another account. The schedule and
 * the other occurrences don't change.
 */
final readonly class CorrectRecurringExpensePayment
{
    public function __construct(private UpdateMovement $update) {}

    /**
     * @throws ValidationException
     */
    public function correct(int $expenseId, CarbonImmutable $dueOn, ?Money $amount = null, ?CarbonImmutable $paidOn = null, ?int $accountId = null): MovementData
    {
        $allocation = RecurringExpense::query()->findOrFail($expenseId)->allocationFor($dueOn);
        $payment = Movement::query()->where('allocation', $allocation->toString())->first()?->toData()
            ?? throw ValidationException::withMessages(['due_on' => "La scadenza del {$dueOn->toDateString()} non ha un pagamento registrato."]);

        return $this->update->update($payment->id, new MovementInput(
            accountId: $accountId ?? $payment->accountId,
            direction: Direction::Out,
            amount: $amount ?? $payment->amount,
            occurredOn: $paidOn ?? $payment->occurredOn,
            description: $payment->description,
            categoryId: $payment->categoryId,
            contactId: $payment->contactId,
            allocation: $allocation,
            isTaxable: $payment->isTaxable,
            notes: $payment->notes,
            isPersonal: $payment->isPersonal,
        ), $allocation);
    }
}
