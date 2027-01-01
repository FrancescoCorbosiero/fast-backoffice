<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Money\Money;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Actions\LogRecurringExpense;
use App\Modules\Cash\Actions\UndoRecurringExpensePayment;
use App\Modules\Cash\Data\RecurringExpenseData;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Queries\Accounts;
use App\Modules\Cash\Queries\Movements;
use App\Modules\Cash\Queries\RecurringExpenses;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class LogRecurringExpenseTool extends Tool
{
    protected string $name = 'log_recurring_expense';

    protected string $title = 'Registra il pagamento di una spesa ricorrente';

    protected string $description = 'Segna come pagata una scadenza di una spesa ricorrente: registra la spesa in cassa e passa alla scadenza successiva. Una scadenza alla volta, dalla più vecchia. Con undo annulla l\'ultimo pagamento registrato per errore.';

    public function __construct(
        private readonly LogRecurringExpense $log,
        private readonly UndoRecurringExpensePayment $undo,
        private readonly RecurringExpenses $expenses,
        private readonly Movements $movements,
        private readonly Accounts $accounts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'recurring_expense_id' => $schema->integer()->description('Da list_recurring_expenses.')->required(),
            'due_on' => $schema->string()->description('La scadenza pagata, YYYY-MM-DD: next_due_on di list_recurring_expenses. Con undo, quella da riaprire.')->required(),
            'paid_on' => $schema->string()->description('Giorno in cui è uscito il denaro, YYYY-MM-DD. Il giorno della scadenza se assente.'),
            'amount' => $schema->string()->description('Solo se questa volta l\'importo è diverso, in euro. Se è cambiato per sempre, correggilo prima con save_recurring_expense.'),
            'account_id' => $schema->integer()->description('Solo se è uscito da un conto diverso dal solito, o se la spesa non ne ha uno.'),
            'undo' => $schema->boolean()->description('Toglie dalla cassa l\'ultimo pagamento registrato di questa spesa: la scadenza torna da pagare.'),
            'confirm_repeated' => $schema->boolean()->description('Solo se il titolare conferma che non è la spesa già registrata con stesso importo, giorno e conto.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'recurring_expense_id' => ['required', 'integer'],
            'due_on' => ['required', Rules::DATE],
            'paid_on' => ['nullable', Rules::DATE],
            'amount' => ['nullable', 'string', Rules::AMOUNT],
            'account_id' => ['nullable', 'integer'],
            'undo' => ['nullable', 'boolean'],
            'confirm_repeated' => ['nullable', 'boolean'],
        ], Rules::MESSAGES);

        $expense = $this->expenses->find(Shape::int($input, 'recurring_expense_id')) ?? throw ValidationException::withMessages(['recurring_expense_id' => 'Questa spesa ricorrente non esiste.']);
        $dueOn = CarbonImmutable::parse(Shape::string($input, 'due_on'))->startOfDay();

        if (Shape::bool($input, 'undo')) {
            return $this->answer($this->undo->undo($expense->id, $dueOn), ['undone' => true]);
        }

        if (! $expense->isActive) {
            throw ValidationException::withMessages(['recurring_expense_id' => 'Questa spesa ricorrente è disattivata.']);
        }
        if (! $dueOn->equalTo($expense->nextDueOn)) {
            throw ValidationException::withMessages(['due_on' => "La scadenza da pagare è quella del {$expense->nextDueOn->toDateString()}. Le precedenti sono già registrate."]);
        }

        $paidOn = isset($input['paid_on']) ? CarbonImmutable::parse(Shape::string($input, 'paid_on'))->startOfDay() : $dueOn;
        if ($paidOn->greaterThan(Date::today())) {
            throw ValidationException::withMessages(['paid_on' => 'Un pagamento non può avere una data futura: se è già uscito prima della scadenza, indica paid_on.']);
        }

        $amount = isset($input['amount']) ? Money::fromDecimal(Shape::string($input, 'amount'), $expense->amount->currency) : $expense->amount;
        $accountId = Shape::int($input, 'account_id') ?: $expense->accountId;
        foreach (Shape::bool($input, 'confirm_repeated') ? [] : $this->movements->between($paidOn, $paidOn, Direction::Out) as $other) {
            if ($other->accountId === $accountId && $other->amount->equals($amount)) {
                throw ValidationException::withMessages(['amount' => "C'è già una spesa con lo stesso importo, lo stesso giorno e lo stesso conto: «{$other->description}» (id {$other->id}). Se è un'altra, conferma con confirm_repeated."]);
            }
        }

        $movement = $this->log->log($expense->id, $paidOn, $accountId, $amount);
        $account = $this->accounts->find($movement->accountId);

        return $this->answer($this->expenses->find($expense->id) ?? $expense, [
            'undone' => false,
            'expense' => Present::movement($movement, $account?->name, null),
            'account_balance' => $account === null ? null : Present::money($account->balance),
        ]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function answer(RecurringExpenseData $expense, array $details): ResponseFactory
    {
        return Response::structured([
            ...$details,
            'name' => $expense->name,
            'next_due_on' => $expense->nextDueOn->toDateString(),
            'is_overdue' => $expense->isOverdue(Date::today()),
            'url' => Present::link($expense->reference()),
        ]);
    }
}
