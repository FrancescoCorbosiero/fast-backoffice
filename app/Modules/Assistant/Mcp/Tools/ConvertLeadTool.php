<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Queries\Homonyms;
use App\Modules\Assistant\Support\Present;
use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Leads\Actions\ConvertLead;
use App\Modules\Leads\Data\ConversionInput;
use App\Modules\Leads\Queries\Leads;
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

/**
 * Only the contact: a website, a domain or a quote have their own tools,
 * which ask for what they need.
 */
#[IsDestructive(false)]
class ConvertLeadTool extends Tool
{
    protected string $name = 'convert_lead';

    protected string $title = 'Un possibile cliente diventa cliente';

    protected string $description = 'Trasforma un lead in cliente con i dati che ha già, e lo segna come vinto. Solo quando il titolare dice che ha accettato: un lead vinto non torna indietro. Se il lead ha un\'attività, il cliente è un\'azienda con quel nome. Dopo, completa i dati con update_client, aggiungi sito e dominio con register_client e fai il preventivo con create_quote.';

    public function __construct(
        private readonly ConvertLead $convert,
        private readonly Leads $leads,
        private readonly FindContact $contacts,
        private readonly Homonyms $homonyms,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'lead_id' => $schema->integer()->description('Da list_leads.')->required(),
            'contact_id' => $schema->integer()->description('Se è già tra i clienti, il suo id da search_contacts: il lead si collega a lui e non si crea nessuno.'),
            'as_company' => $schema->boolean()->description('true se il nome del lead è quello di un\'azienda. Non serve se il lead ha un\'attività.'),
            'allow_homonym' => $schema->boolean()->description('Solo se il titolare conferma che il nuovo cliente non è quello omonimo già presente.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'lead_id' => ['required', 'integer'],
            'contact_id' => ['nullable', 'integer'],
            'as_company' => ['nullable', 'boolean'],
            'allow_homonym' => ['nullable', 'boolean'],
        ]);

        $lead = $this->leads->find(Shape::int($input, 'lead_id'))
            ?? throw ValidationException::withMessages(['lead_id' => 'Questo lead non esiste.']);
        if (! $lead->status->isOpen()) {
            throw ValidationException::withMessages(['lead_id' => $lead->contactId === null
                ? 'Questo lead è perso: se ha cambiato idea riaprilo prima con save_lead.'
                : "Questo lead è già diventato cliente (id {$lead->contactId})."]);
        }

        $existing = isset($input['contact_id'])
            ? ($this->contacts->resolve(Shape::int($input, 'contact_id')) ?? throw ValidationException::withMessages(['contact_id' => 'Questo cliente non esiste.']))
            : null;
        $same = $existing === null && ! Shape::bool($input, 'allow_homonym') ? $this->homonyms->find($lead->company ?? $lead->name, $lead->email) : null;
        if ($same !== null) {
            throw ValidationException::withMessages(['contact_id' => "Esiste già {$same->displayName} (id {$same->id}) con lo stesso nome o la stessa email. Passa il suo contact_id, oppure conferma che è un'altra persona."]);
        }

        $result = $this->convert->convert($lead->id, new ConversionInput(existingContactId: $existing?->id, asCompany: Shape::bool($input, 'as_company')));
        $contact = $this->contacts->byId($result->contactId)
            ?? throw ValidationException::withMessages(['contact_id' => 'Questo cliente non esiste.']);

        return Response::structured([
            'contact_created' => $result->contactCreated,
            'contact' => Present::contact($contact),
            'missing_for_invoicing' => Present::missingForInvoicing($contact),
            'lead' => Present::lead($result->lead, CarbonImmutable::instance(Date::today()), whole: true),
        ]);
    }
}
