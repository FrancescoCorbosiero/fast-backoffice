<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Changes;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Journal\Actions\SaveEntry;
use App\Modules\Journal\Data\EntryData;
use App\Modules\Journal\Data\EntryInput;
use App\Modules\Journal\Enums\EntryKind;
use App\Modules\Journal\Queries\Journal;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class SaveJournalEntryTool extends Tool
{
    protected string $name = 'save_journal_entry';

    protected string $title = 'Annota nel diario';

    protected string $description = 'Scrive nel diario ciò che non crea un documento: un lavoro, una telefonata, una decisione, una cosa da fare, un monologo. Con entry_id corregge un\'annotazione: cambiano solo i campi indicati. Una cosa da fare, quando è fatta, si corregge in work, call o decision con il giorno in cui è stata fatta. Un monologo è privato e il suo testo non si cambia da qui.';

    public function __construct(
        private readonly SaveEntry $save,
        private readonly Journal $journal,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entry_id' => $schema->integer()->description('Solo per correggere un\'annotazione, da list_journal.'),
            'kind' => $schema->string()->enum(array_column(EntryKind::cases(), 'value'))->description('work: lavoro fatto. call: telefonata o incontro. decision: decisione presa. todo: da fare. monologue: pensieri a ruota libera del titolare. Obbligatorio per una nuova annotazione.'),
            'text' => $schema->string()->description('Una o due frasi, al massimo 2000 caratteri. Per un monologo il testo integrale del titolare, parola per parola, fino a 50000 caratteri: se è più lungo dividilo. Obbligatorio per una nuova annotazione.'),
            'occurred_on' => $schema->string()->description('YYYY-MM-DD, mai futuro. Oggi se assente.'),
            'contact_id' => $schema->integer()->description('Cliente, da search_contacts. Mai per un monologo. 0 per toglierlo.'),
            'website_id' => $schema->integer()->description('Sito, da contact_overview: porta con sé il suo cliente. Mai per un monologo. 0 per toglierlo.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'entry_id' => ['nullable', 'integer'],
            'kind' => ['required_without:entry_id', 'nullable', Rule::enum(EntryKind::class)],
            'text' => ['required_without:entry_id', 'nullable', 'string'],
            'occurred_on' => ['nullable', Rules::DATE],
            'contact_id' => ['nullable', 'integer'],
            'website_id' => ['nullable', 'integer'],
        ], Rules::MESSAGES);
        $input = Rules::withoutBlank($input, ['kind', 'text', 'occurred_on']);

        $existing = isset($input['entry_id'])
            ? ($this->journal->find(Shape::int($input, 'entry_id')) ?? throw ValidationException::withMessages(['entry_id' => 'Questa annotazione non esiste.']))
            : null;

        if ($existing?->kind === EntryKind::Monologue && isset($input['text'])) {
            throw ValidationException::withMessages(['text' => 'Il testo di un monologo resta com\'è stato detto: per aggiungere altro, scrivi un nuovo monologo.']);
        }

        $current = $existing === null
            ? ['kind' => null, 'occurred_on' => Date::today()->toDateString(), 'text' => null, 'contact_id' => null, 'website_id' => null]
            : self::fields($existing);
        $new = EntryInput::fromArray(Changes::merge($current, $input));

        $saved = $this->save->save($new, $existing?->id);

        return Response::structured([
            'created' => $existing === null,
            'entry' => Present::journalEntry($saved),
            'changes' => $existing === null ? [] : Changes::between($current, self::fields($saved)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(EntryData $entry): array
    {
        return [
            'kind' => $entry->kind->value,
            'occurred_on' => $entry->occurredOn->toDateString(),
            'text' => $entry->text,
            'contact_id' => $entry->contactId,
            'website_id' => $entry->websiteId,
        ];
    }
}
