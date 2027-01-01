<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Leads\Data\LeadData;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Queries\Leads;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListLeadsTool extends Tool
{
    protected string $name = 'list_leads';

    protected string $title = 'Possibili clienti';

    protected string $description = 'I lead, cioè i possibili clienti: prima chi va risentito prima, al massimo 100. Mostra quelli aperti se non indichi uno stato. Dice anche quanti sono in ogni stato e le provenienze già usate. Nell\'elenco le note lunghe sono tagliate all\'inizio; con lead_id leggi un solo lead per intero.';

    private const int LIMIT = 100;

    public function __construct(private readonly Leads $leads) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'lead_id' => $schema->integer()->description('Un solo lead, con le note intere. Gli altri filtri non contano.'),
            'status' => $schema->string()->enum(['open', ...array_column(LeadStatus::cases(), 'value'), 'all'])->description('open: nuovi, contattati e qualificati. new: mai sentito. contacted: sentito. qualified: interessato davvero. won: diventato cliente. lost: perso.'),
            'due_by' => $schema->string()->description('YYYY-MM-DD, compreso: solo chi va risentito entro quel giorno, ritardi inclusi.'),
            'source' => $schema->string()->description('Provenienza, scritta come in sources.'),
            'term' => $schema->string()->description('Parte di nome, attività, email, telefono o note.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'lead_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['open', ...array_column(LeadStatus::cases(), 'value'), 'all'])],
            'due_by' => ['nullable', Rules::DATE],
            'source' => ['nullable', 'string', 'max:60'],
            'term' => ['nullable', 'string', 'max:200'],
        ], Rules::MESSAGES);
        $today = CarbonImmutable::instance(Date::today());

        if (isset($input['lead_id'])) {
            $lead = $this->leads->find(Shape::int($input, 'lead_id'))
                ?? throw ValidationException::withMessages(['lead_id' => 'Questo lead non esiste.']);

            return Response::structured(['more_not_shown' => false, 'leads' => [Present::lead($lead, $today, whole: true)]]);
        }

        $status = Shape::string($input, 'status', 'open');
        $one = LeadStatus::tryFrom($status);
        $dueBy = Shape::nullableString($input, 'due_by');
        $found = $this->leads->search(
            statuses: match (true) {
                $one !== null => [$one],
                $status === 'all' => LeadStatus::cases(),
                default => LeadStatus::open(),
            },
            source: Shape::nullableString($input, 'source'),
            dueBy: $dueBy === null ? null : CarbonImmutable::parse($dueBy),
            term: Shape::nullableString($input, 'term'),
            limit: self::LIMIT + 1,
        );

        $sources = $this->leads->sources();

        return Response::structured([
            'more_not_shown' => count($found) > self::LIMIT,
            'leads' => array_map(fn (LeadData $lead): array => Present::lead($lead, $today), array_slice($found, 0, self::LIMIT)),
            'by_status' => $this->leads->pipeline(),
            'sources' => array_map(fn (string $source, int $count): array => ['source' => $source, 'leads' => $count], array_keys($sources), $sources),
        ]);
    }
}
