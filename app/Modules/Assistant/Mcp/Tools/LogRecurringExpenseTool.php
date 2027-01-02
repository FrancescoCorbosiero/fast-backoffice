<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Money\Money;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Actions\CorrectRecurringExpensePayment;
use App\Modules\Cash\Actions\LogRecurringExpense;
use App\Modules\Cash\Actions\SkipRecurringExpense;
use App\Modules\Cash\Actions\UndoRecurringExpensePayment;
use App\Modules\Cash\Data\MovementData;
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

    protected string $title = 'Corregge, salta o registra una scadenza';

    protected string $description = 'Ciò che è andato diversamente dal previsto in una spesa ricorrente. Di norma i pagamenti si registrano da soli alla scadenza: non chiedere conferma al titolare. action: correct cambia importo, giorno o conto di un pagamento già registrato; skip salta la scadenza aperta, senza muovere denaro; undo riapre l\'ultima scadenza pagata o saltata, che poi attende pay o skip; pay registra la scadenza aperta, se è stata pagata in anticipo o se la spesa non si registra da sola.';

    public function __construct(
        private readonly LogRecurringExpense $log,
        private readonly UndoRecurringExpensePayment $undo,
        private readonly SkipRecurringExpense $skip,
        private readonly CorrectRecurringExpensePayment $correct,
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
            'due_on' => $schema->string()->description('La scadenza, YYYY-MM-DD. Con pay e skip è next_due_on di list_recurring_expenses; con correct e undo una già registrata.')->required(),
            'action' => $schema->string()->enum(['pay', 'correct', 'skip', 'undo'])->required(),
            'paid_on' => $schema->string()->description('Giorno in cui è uscito il denaro, YYYY-MM-DD. Con pay, il giorno della scadenza se assente.'),
            'amount' => $schema->string()->description('Solo se questa volta l\'importo è diverso, in euro. Se è cambiato per sempre, correggilo prima con save_recurring_expense.'),
            'account_id' => $schema->integer()->description('Solo se è uscito da un conto diverso dal solito, o se la spesa non ne ha uno.'),
            'confirm_repeated' => $schema->boolean()->description('Solo se il titolare conferma che non è la spesa già registrata con stesso importo, giorno e conto.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'recurring_expense_id' => ['required', 'integer'],
            'due_on' => ['required', Rules::DATE],
            'action' => ['required', 'in:pay,correct,skip,undo'],
            'paid_on' => ['nullable', Rules::DATE],
            'amount' => ['nullable', 'string', Rules::AMOUNT],
            'account_id' => ['nullable', 'integer'],
            'confirm_repeated' => ['nullable', 'boolean'],
        ], Rules::MESSAGES);

        $expense = $this->expenses->find(Shape::int($input, 'recurring_expense_id')) ?? throw ValidationException::withMessages(['recurring_expense_id' => 'Questa spesa ricorrente non esiste.']);
        $dueOn = CarbonImmutable::parse(Shape::string($input, 'due_on'))->startOfDay();

        $action = Shape::string($input, 'action');

        if ($action === 'undo') {
            return $this->answer($this->undo->undo($expense->id, $dueOn), ['action' => $action]);
        }
        if ($action !== 'correct' && ! $expense->isActive) {
            throw ValidationException::withMessages(['recurring_expense_id' => 'Questa spesa ricorrente è disattivata.']);
        }
        if ($action === 'skip') {
            return $this->answer($this->skip->skip($expense->id, $dueOn), ['action' => $action]);
        }

        $paidOn = isset($input['paid_on']) ? CarbonImmutable::parse(Shape::string($input, 'paid_on'))->startOfDay() : null;
        $amount = isset($input['amount']) ? Money::fromDecimal(Shape::string($input, 'amount'), $expense->amount->currency) : null;
        $accountId = Shape::int($input, 'account_id') ?: null;
        if (($paidOn ?? ($action === 'pay' ? $dueOn : null))?->greaterThan(Date::today()) === true) {
            throw ValidationException::withMessages(['paid_on' => 'Un pagamento non può avere una data futura: se è già uscito prima della scadenza, indica paid_on.']);
        }

        if ($action === 'correct') {
            if ($paidOn === null && $amount === null && $accountId === null) {
                throw ValidationException::withMessages(['amount' => 'Indica che cosa correggere: amount, paid_on o account_id.']);
            }

            return $this->paid($action, $expense, $this->correct->correct($expense->id, $dueOn, $amount, $paidOn, $accountId));
        }

        $this->refuseRepeated($paidOn ?? $dueOn, $amount ?? $expense->amount, $accountId ?? $expense->accountId, Shape::bool($input, 'confirm_repeated'));

        return $this->paid($action, $expense, $this->log->log($expense->id, $paidOn, $accountId, $amount, $dueOn));
    }

    private function refuseRepeated(CarbonImmutable $paidOn, Money $amount, ?int $accountId, bool $confirmed): void
    {
        foreach ($confirmed ? [] : $this->movements->between($paidOn, $paidOn, Direction::Out) as $other) {
            if ($other->accountId === $accountId && $other->amount->equals($amount)) {
                throw ValidationException::withMessages(['amount' => "C'è già una spesa con lo stesso importo, lo stesso giorno e lo stesso conto: «{$other->description}» (id {$other->id}). Se è un'altra, conferma con confirm_repeated."]);
            }
        }
    }

    private function paid(string $action, RecurringExpenseData $expense, MovementData $movement): ResponseFactory
    {
        $account = $this->accounts->find($movement->accountId);

        return $this->answer($this->expenses->find($expense->id) ?? $expense, [
            'action' => $action,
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
            'logs_itself_on_next_due' => $expense->logsItself(),
            'url' => Present::link($expense->reference()),
        ]);
    }
}
