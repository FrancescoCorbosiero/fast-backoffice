<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Enums\CategoryKind;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Queries\Accounts;
use App\Modules\Cash\Queries\Categories;
use App\Modules\Cash\Queries\Movements;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListExpensesTool extends Tool
{
    protected string $name = 'list_expenses';

    protected string $title = 'Spese';

    protected string $description = 'Le spese di un periodo, dalla più recente, con conto e categoria. Il mese in corso se non indichi le date. Restituisce al massimo 100 spese.';

    private const int LIMIT = 100;

    public function __construct(
        private readonly Movements $movements,
        private readonly Accounts $accounts,
        private readonly Categories $categories,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('YYYY-MM-DD.'),
            'to' => $schema->string()->description('YYYY-MM-DD, compreso.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'from' => ['nullable', Rules::DATE],
            'to' => ['nullable', Rules::DATE, 'after_or_equal:from'],
        ], Rules::MESSAGES);

        $from = Shape::nullableString($input, 'from');
        $to = Shape::nullableString($input, 'to');
        $from = $from === null ? Date::today()->startOfMonth() : CarbonImmutable::parse($from);
        $to = $to === null ? Date::today() : CarbonImmutable::parse($to);
        $accounts = $this->accounts->options(activeOnly: false);
        $categories = $this->categories->options(CategoryKind::Expense);
        $found = $this->movements->between($from, $to, Direction::Out, self::LIMIT + 1);

        return Response::structured([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'more_not_shown' => count($found) > self::LIMIT,
            'expenses' => array_map(
                fn (MovementData $expense): array => Present::expense($expense, $accounts[$expense->accountId] ?? null, $categories[$expense->categoryId ?? 0] ?? null),
                array_slice($found, 0, self::LIMIT),
            ),
        ]);
    }
}
