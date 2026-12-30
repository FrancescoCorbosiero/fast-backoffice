<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Journal\Data\EntryData;
use App\Modules\Journal\Enums\EntryKind;
use App\Modules\Journal\Queries\Journal;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListJournalTool extends Tool
{
    protected string $name = 'list_journal';

    protected string $title = 'Diario';

    protected string $description = 'Le annotazioni del diario, dalla più recente, al massimo 100: per periodo, tipo, cliente, sito o parola. Nell\'elenco i testi lunghi sono tagliati; con entry_id leggi una sola annotazione per intero. I monologhi sono privati: compaiono solo se chiedi kind monologue.';

    private const int LIMIT = 100;

    public function __construct(
        private readonly Journal $journal,
        private readonly FindContact $contacts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entry_id' => $schema->integer()->description('Una sola annotazione, con il testo intero. Gli altri filtri non contano.'),
            'kind' => $schema->string()->enum(array_column(EntryKind::cases(), 'value'))->description('todo: le cose ancora da fare. monologue: i monologhi. Tutto tranne i monologhi se assente.'),
            'from' => $schema->string()->description('YYYY-MM-DD.'),
            'to' => $schema->string()->description('YYYY-MM-DD, compreso.'),
            'contact_id' => $schema->integer()->description('Da search_contacts.'),
            'website_id' => $schema->integer()->description('Da contact_overview.'),
            'term' => $schema->string()->description('Parole contenute nel testo, così come sono scritte.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'entry_id' => ['nullable', 'integer'],
            'kind' => ['nullable', Rule::enum(EntryKind::class)],
            'from' => ['nullable', Rules::DATE],
            'to' => ['nullable', Rules::DATE],
            'contact_id' => ['nullable', 'integer'],
            'website_id' => ['nullable', 'integer'],
            'term' => ['nullable', 'string', 'max:200'],
        ], Rules::MESSAGES);

        if (isset($input['entry_id'])) {
            $entry = $this->journal->find(Shape::int($input, 'entry_id'))
                ?? throw ValidationException::withMessages(['entry_id' => 'Questa annotazione non esiste.']);

            return Response::structured(['more_not_shown' => false, 'entries' => [Present::journalEntry($entry, whole: true)]]);
        }

        $contact = isset($input['contact_id'])
            ? ($this->contacts->resolve(Shape::int($input, 'contact_id')) ?? throw ValidationException::withMessages(['contact_id' => 'Questo cliente non esiste.']))
            : null;
        $from = Shape::nullableString($input, 'from');
        $to = Shape::nullableString($input, 'to');
        $found = $this->journal->search(
            kind: EntryKind::tryFrom(Shape::string($input, 'kind')),
            from: $from === null ? null : CarbonImmutable::parse($from),
            to: $to === null ? null : CarbonImmutable::parse($to),
            contactId: $contact?->id,
            websiteId: isset($input['website_id']) ? Shape::int($input, 'website_id') : null,
            term: Shape::nullableString($input, 'term'),
            limit: self::LIMIT + 1,
        );

        return Response::structured([
            'more_not_shown' => count($found) > self::LIMIT,
            'entries' => array_map(fn (EntryData $entry): array => Present::journalEntry($entry), array_slice($found, 0, self::LIMIT)),
        ]);
    }
}
