<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Data\MovementData;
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

/**
 * What list_expenses and list_income share.
 */
abstract class ListMovementsTool extends Tool
{
    private const int LIMIT = 100;

    public function __construct(
        private readonly Movements $movements,
        private readonly Accounts $accounts,
        private readonly Categories $categories,
    ) {}

    abstract protected function direction(): Direction;

    /**
     * What only one of the two lists says about its movements.
     *
     * @param  list<MovementData>  $movements
     * @return array<int, array<string, mixed>> by movement id
     */
    protected function details(array $movements): array
    {
        return [];
    }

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
        $categories = $this->categories->options($this->direction()->categoryKind());
        $found = $this->movements->between($from, $to, $this->direction(), self::LIMIT + 1);

        $shown = array_slice($found, 0, self::LIMIT);
        $details = $this->details($shown);

        return Response::structured([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'more_not_shown' => count($found) > self::LIMIT,
            $this->direction() === Direction::Out ? 'expenses' : 'income' => array_map(
                fn (MovementData $movement): array => [...Present::movement($movement, $accounts[$movement->accountId] ?? null, $categories[$movement->categoryId ?? 0] ?? null), ...$details[$movement->id] ?? []],
                $shown,
            ),
        ]);
    }
}
