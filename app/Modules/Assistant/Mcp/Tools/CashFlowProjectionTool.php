<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Cash\Data\ExpectedFlow;
use App\Modules\Cash\Data\ProjectedMonth;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Queries\CashFlowProjection;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class CashFlowProjectionTool extends Tool
{
    private const int MAX_FLOWS = 200;

    protected string $name = 'cash_flow_projection';

    protected string $title = 'Previsione di cassa';

    protected string $description = 'Il denaro atteso in entrata e in uscita nei prossimi mesi, mese per mese e voce per voce: fatture da incassare, canoni avviati, spese ricorrenti, rinnovi di domini e hosting con un costo. Comprende le spese personali, che expected_out_personal dà a parte. Le voci in ritardo contano nel primo mese. Non include i saldi dei conti, né ciò che non è registrato.';

    public function __construct(private readonly CashFlowProjection $projection) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['months' => $schema->integer()->min(1)->max(24)->description('Quanti mesi, compreso quello in corso. 6 se assente.')];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate(['months' => ['nullable', 'integer', 'min:1', 'max:24']]);
        $projection = $this->projection->project(Date::today(), isset($input['months']) ? Shape::int($input, 'months') : 6);

        return Response::structured([
            'today' => $projection->today->toDateString(),
            'expected_in' => Present::money($projection->in),
            'expected_out' => Present::money($projection->out),
            'expected_out_personal' => Present::money($projection->personalOut()),
            'net' => Present::money($projection->net()),
            'months' => array_map(fn (ProjectedMonth $month): array => [
                'month' => $month->key(),
                'in' => Present::money($month->in),
                'out' => Present::money($month->out),
                'net' => Present::money($month->net()),
            ], $projection->months),
            'more_not_shown' => count($projection->flows) > self::MAX_FLOWS,
            'items' => array_map(fn (ExpectedFlow $flow): array => [
                'date' => $flow->date->toDateString(),
                'direction' => $flow->direction === Direction::In ? 'in' : 'out',
                'amount' => Present::money($flow->amount),
                'description' => $flow->description,
                'source' => $flow->source,
                'is_personal' => $flow->isPersonal,
                'is_overdue' => $projection->isOverdue($flow),
            ], array_slice($projection->flows, 0, self::MAX_FLOWS)),
        ]);
    }
}
