<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Money\Money;
use App\Modules\Assistant\Support\Present;
use App\Modules\Cash\Data\RecurringExpenseData;
use App\Modules\Cash\Queries\Accounts;
use App\Modules\Cash\Queries\Categories;
use App\Modules\Cash\Queries\RecurringExpenses;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListRecurringExpensesTool extends Tool
{
    protected string $name = 'list_recurring_expenses';

    protected string $title = 'Spese ricorrenti';

    protected string $description = 'Le spese che tornano a cadenza fissa (server, software, contributi), con importo, prossima scadenza e costo totale in un anno, dell\'attività e personale. is_overdue: la scadenza è passata e il pagamento non è registrato.';

    public function __construct(
        private readonly RecurringExpenses $expenses,
        private readonly Accounts $accounts,
        private readonly Categories $categories,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['include_inactive' => $schema->boolean()->description('Anche le spese disattivate.')];
    }

    /**
     * @param  list<RecurringExpenseData>  $expenses
     */
    private static function perYear(array $expenses, bool $personal): Money
    {
        return Money::sum(array_map(
            fn (RecurringExpenseData $expense): Money => $expense->amount->multipliedBy(intdiv(12, $expense->frequency->months())),
            array_filter($expenses, fn (RecurringExpenseData $expense): bool => $expense->isPersonal === $personal),
        ));
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate(['include_inactive' => ['nullable', 'boolean']]);
        $today = Date::today();
        $active = $this->expenses->active();
        $expenses = Shape::bool($input, 'include_inactive') ? $this->expenses->all() : $active;

        return Response::structured([
            'today' => $today->toDateString(),
            'business_total_per_year' => Present::money(self::perYear($active, personal: false)),
            'personal_total_per_year' => Present::money(self::perYear($active, personal: true)),
            'recurring_expenses' => array_map(fn (RecurringExpenseData $e): array => Present::recurringExpense(
                $e,
                $e->accountId === null ? null : $this->accounts->find($e->accountId)?->name,
                $e->categoryId === null ? null : $this->categories->find($e->categoryId)?->name,
                $today,
            ), $expenses),
        ]);
    }
}
