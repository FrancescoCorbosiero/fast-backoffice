<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Queries\Movements;
use App\Modules\Invoicing\Actions\MarkIncomeInvoiced;
use App\Modules\Invoicing\Actions\ReopenIncomeInvoicing;
use App\Modules\Invoicing\Data\IncomeInvoicingInput;
use App\Modules\Invoicing\Queries\PendingInvoices;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class MarkIncomeInvoicedTool extends Tool
{
    protected string $name = 'mark_income_invoiced';

    protected string $title = 'Segna una entrata come fatturata';

    protected string $description = 'Segna la fattura che il titolare ha già emesso sul portale dell\'Agenzia per una entrata, oppure che non è dovuta. Ripetuto, corregge; con to_issue, l\'entrata torna da fatturare. Non emette e non invia nulla.';

    public function __construct(
        private readonly MarkIncomeInvoiced $mark,
        private readonly ReopenIncomeInvoicing $reopen,
        private readonly PendingInvoices $pending,
        private readonly Movements $movements,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'income_ids' => $schema->array()->min(1)->max(50)->items($schema->integer())->description('Da invoices_to_issue o list_income. Più di una solo se un\'unica fattura le copre tutte.')->required(),
            'outcome' => $schema->string()->enum(['issued', 'not_due', 'to_issue'])->description('issued: emessa sul portale. not_due: non dovuta. to_issue: toglie il segno messo per errore.')->required(),
            'number' => $schema->string()->description('Per issued: il numero della fattura sul portale. Chiedilo al titolare.'),
            'issued_on' => $schema->string()->description('Per issued: la data scritta sulla fattura, YYYY-MM-DD.'),
            'reason' => $schema->string()->description('Per not_due: il motivo detto dal titolare. Per denaro proprio, prestiti o rimborsi usa invece save_income con counts_as_revenue false.'),
            'confirm_same_invoice' => $schema->boolean()->description('Solo se il titolare conferma che la fattura copre anche l\'entrata già segnata con lo stesso numero.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'income_ids' => ['required', 'array', 'min:1', 'max:50'],
            'income_ids.*' => ['integer'],
            'outcome' => ['required', 'in:issued,not_due,to_issue'],
            'number' => ['required_if:outcome,issued', 'nullable', 'string', 'max:20'],
            'issued_on' => ['required_if:outcome,issued', 'nullable', Rules::DATE],
            'reason' => ['required_if:outcome,not_due', 'nullable', 'string', 'max:200'],
            'confirm_same_invoice' => ['nullable', 'boolean'],
        ], [...Rules::MESSAGES, 'required_if' => 'Con outcome :value serve il campo :attribute: chiedilo al titolare.']);

        $ids = array_values(array_unique(Shape::intMap($input, 'income_ids')));
        $before = $this->pending->outcomes($ids);

        if ($input['outcome'] === 'to_issue') {
            foreach ($ids as $id) {
                $this->reopen->reopen($id);
            }
        } else {
            $this->mark->mark($ids, $input['outcome'] === 'issued'
                ? IncomeInvoicingInput::issued(Shape::string($input, 'number'), CarbonImmutable::parse(Shape::string($input, 'issued_on')), Shape::bool($input, 'confirm_same_invoice'))
                : IncomeInvoicingInput::notDue(Shape::string($input, 'reason')));
        }

        $after = $this->pending->outcomes($ids);
        $today = Date::today();
        $income = [];
        foreach ($this->movements->byIds($ids) as $id => $movement) {
            $income[] = [
                'income_id' => $id,
                'description' => $movement->description,
                'amount' => Present::money($movement->amount),
                'received_on' => $movement->occurredOn->toDateString(),
                'invoice' => Present::incomeInvoice($movement, $after[$id] ?? null, $today),
                'invoice_before' => Present::incomeInvoice($movement, $before[$id] ?? null, $today),
            ];
        }

        return Response::structured(['income' => $income, 'still_to_issue_or_send' => count($this->pending->all())]);
    }
}
