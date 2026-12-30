<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Domains\Queries\Domains;
use App\Modules\Invoicing\Data\InvoiceData;
use App\Modules\Invoicing\Queries\Invoices;
use App\Modules\Invoicing\Queries\RecurringInvoices;
use App\Modules\Journal\Data\EntryData;
use App\Modules\Journal\Queries\Journal;
use App\Modules\Quotes\Data\QuoteData;
use App\Modules\Quotes\Queries\Quotes;
use App\Modules\Repositories\Data\RepositoryData;
use App\Modules\Repositories\Queries\Repositories;
use App\Modules\Websites\Data\WebsiteData;
use App\Modules\Websites\Queries\Websites;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ContactOverviewTool extends Tool
{
    protected string $name = 'contact_overview';

    protected string $title = 'Scheda cliente';

    protected string $description = 'Tutto su un cliente: anagrafica, siti con il canone, domini, repository, ultimi preventivi, ultime fatture e ultime annotazioni del diario.';

    public function __construct(
        private readonly FindContact $contacts,
        private readonly Websites $websites,
        private readonly Domains $domains,
        private readonly Repositories $repositories,
        private readonly Quotes $quotes,
        private readonly Invoices $invoices,
        private readonly RecurringInvoices $schedules,
        private readonly Journal $journal,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->integer()->description('Id del cliente, da search_contacts.')->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate(['contact_id' => ['required', 'integer']]);
        $contact = $this->contacts->resolve(Shape::int($input, 'contact_id'))
            ?? throw ValidationException::withMessages(['contact_id' => 'Questo cliente non esiste.']);
        $today = Date::today();
        $websites = $this->websites->forContact($contact->id);

        return Response::structured([
            'contact' => [
                ...Present::contact($contact),
                'tax_code' => $contact->taxCode,
                'sdi_code' => $contact->sdiCode,
                'pec' => $contact->pec,
                'address' => trim(implode(' ', array_filter([$contact->address->street, $contact->address->streetNumber, $contact->address->postcode, $contact->address->city, $contact->address->province]))),
                'notes' => $contact->notes,
            ],
            'websites' => array_map(fn (WebsiteData $website): array => $this->website($website), $websites),
            'domains' => array_map(fn (DomainData $domain): array => Present::domain($domain), $this->domains->forContact($contact->id)),
            'repositories' => array_map(
                fn (RepositoryData $repository): array => Present::repository($repository),
                $this->repositories->forContactAndWebsites($contact->id, array_map(fn (WebsiteData $website): int => $website->id, $websites)),
            ),
            'latest_quotes' => array_map(fn (QuoteData $quote): array => Present::quote($quote, $today), $this->quotes->forContact($contact->id, 20)),
            'latest_invoices' => array_map(fn (InvoiceData $invoice): array => Present::invoice($invoice, $today), $this->invoices->forContact($contact->id, 20)),
            'latest_journal' => array_map(fn (EntryData $entry): array => Present::journalEntry($entry), $this->journal->forContact($contact->id, 20)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function website(WebsiteData $website): array
    {
        $schedule = $website->subscriptionId === null ? null : $this->schedules->find($website->subscriptionId);

        return [...Present::website($website), 'subscription' => $schedule === null ? null : Present::subscription($schedule)];
    }
}
