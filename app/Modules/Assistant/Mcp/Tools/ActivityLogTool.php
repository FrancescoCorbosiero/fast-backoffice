<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Queries\ActivityLog;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Audit\Data\AuditEntryData;
use App\Modules\Contacts\Queries\FindContact;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ActivityLogTool extends Tool
{
    protected string $name = 'activity_log';

    protected string $title = 'Registro delle operazioni';

    protected string $description = 'Che cosa è stato registrato o cambiato nel gestionale, dal più recente: chi, quando, su che cosa, e se è passato da Claude. Per tutto lo studio o per un solo cliente, con i suoi siti, domini e documenti. Gli ultimi 7 giorni se non indichi le date. Restituisce al massimo 200 voci.';

    private const int LIMIT = 200;

    public function __construct(
        private readonly ActivityLog $log,
        private readonly FindContact $contacts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('YYYY-MM-DD.'),
            'to' => $schema->string()->description('YYYY-MM-DD, compreso. Oggi se assente.'),
            'contact_id' => $schema->integer()->description('Solo ciò che riguarda questo cliente, da search_contacts.'),
            'only_claude' => $schema->boolean()->description('Solo ciò che è stato fatto da Claude.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'from' => ['nullable', Rules::DATE],
            'to' => ['nullable', Rules::DATE],
            'contact_id' => ['nullable', 'integer'],
            'only_claude' => ['nullable', 'boolean'],
        ], Rules::MESSAGES);

        $to = Shape::nullableString($input, 'to');
        $to = $to === null ? Date::today() : CarbonImmutable::parse($to);
        $from = Shape::nullableString($input, 'from');
        $from = $from === null ? $to->subDays(6) : CarbonImmutable::parse($from);

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages(['from' => 'Il periodo finisce prima di cominciare.']);
        }

        $contact = isset($input['contact_id'])
            ? ($this->contacts->resolve(Shape::int($input, 'contact_id')) ?? throw ValidationException::withMessages(['contact_id' => 'Questo cliente non esiste.']))
            : null;
        $found = $this->log->between($from, $to, $contact?->id, Shape::bool($input, 'only_claude'), self::LIMIT + 1);

        return Response::structured([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'contact' => $contact?->displayName,
            'more_not_shown' => count($found) > self::LIMIT,
            'entries' => array_map(fn (AuditEntryData $entry): array => Present::auditEntry($entry), array_slice($found, 0, self::LIMIT)),
        ]);
    }
}
