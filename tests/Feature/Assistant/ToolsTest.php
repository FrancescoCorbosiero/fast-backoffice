<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Assistant\Mcp\BackofficeServer;
use App\Modules\Assistant\Mcp\Tools\ContactOverviewTool;
use App\Modules\Assistant\Mcp\Tools\CreateQuoteTool;
use App\Modules\Assistant\Mcp\Tools\FindInvoicesTool;
use App\Modules\Assistant\Mcp\Tools\LatePaymentsTool;
use App\Modules\Assistant\Mcp\Tools\ListAccountsTool;
use App\Modules\Assistant\Mcp\Tools\ListServicesTool;
use App\Modules\Assistant\Mcp\Tools\MonthlyReportTool;
use App\Modules\Assistant\Mcp\Tools\RecordPaymentTool;
use App\Modules\Assistant\Mcp\Tools\RegisterClientTool;
use App\Modules\Assistant\Mcp\Tools\SearchContactsTool;
use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Cash\Models\Movement;
use App\Modules\Catalog\Models\Service;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Domains\Models\Domain;
use App\Modules\Invoicing\Actions\CreateCreditNote;
use App\Modules\Invoicing\Actions\CreatePaymentRequest;
use App\Modules\Invoicing\Actions\IssueInvoice;
use App\Modules\Invoicing\Actions\RecordPayment;
use App\Modules\Invoicing\Data\DraftInput;
use App\Modules\Invoicing\Data\PaymentInput;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Settings\Enums\RegimeFiscale;
use App\Modules\Websites\Models\Website;
use Carbon\CarbonImmutable;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\TestResponse;
use Tests\Feature\Invoicing\Studio;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-05-20 10:00'));
    Studio::configure();
});

/**
 * @param  class-string<Laravel\Mcp\Server\Tool>  $tool
 * @param  array<string, mixed>  $arguments
 */
function claude(string $tool, array $arguments = []): TestResponse
{
    return BackofficeServer::actingAs(User::query()->first() ?? User::factory()->create())->tool($tool, $arguments);
}

/**
 * @param  class-string<Laravel\Mcp\Server\Tool>  $tool
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function claudeReads(string $tool, array $arguments = []): array
{
    $data = [];
    claude($tool, $arguments)->assertOk()->assertStructuredContent(function (AssertableJson $json) use (&$data): void {
        $data = $json->etc()->toArray();
    });

    return $data;
}

// --- "registra un nuovo cliente"

it('registers a client with their website and domain, all linked', function (): void {
    $data = claudeReads(RegisterClientTool::class, [
        'contact' => ['kind' => 'company', 'business_name' => 'Fioreria Prova Srl', 'email' => 'Info@Fioreria.test', 'vat_number' => '04827193048', 'city' => 'Lodi', 'province' => 'LO'],
        'website' => ['url' => 'https://fioreria.test'],
        'domain' => ['name' => 'fioreria.test', 'expires_on' => '2027-03-01', 'renewal_cost' => '12,50'],
    ]);

    $contact = Contact::query()->sole();
    $website = Website::query()->sole();
    $domain = Domain::query()->sole();
    expect($contact->display_name)->toBe('Fioreria Prova Srl')
        ->and($contact->roles)->toContain('client')
        ->and($contact->email)->toBe('info@fioreria.test')
        ->and($website->contact_id)->toBe($contact->id)
        ->and($website->name)->toBe('Fioreria Prova Srl')
        ->and($domain->contact_id)->toBe($contact->id)
        ->and($domain->website_id)->toBe($website->id)
        ->and($domain->renewal_cost_cents)->toBe(1250)
        ->and($data['contact']['url'])->toEndWith("/admin/contacts/{$contact->id}")
        ->and($data['missing_for_invoicing'])->toBe(['indirizzo completo (via, CAP, comune, provincia)'])
        ->and(AuditEntry::query()->pluck('action')->all())->toContain('contacts.contact.created', 'websites.website.created', 'domains.domain.created');
});

it('registers nothing when one part is wrong', function (): void {
    claude(RegisterClientTool::class, [
        'contact' => ['kind' => 'individual', 'first_name' => 'Anna', 'last_name' => 'Prova'],
        'website' => ['url' => 'https://anna.test'],
        'domain' => ['name' => 'not a domain', 'expires_on' => '2027-03-01'],
    ])->assertHasErrors(['Scrivi un nome di dominio']);

    expect(Contact::query()->count())->toBe(0)->and(Website::query()->count())->toBe(0)->and(AuditEntry::query()->where('action', 'like', '%created')->count())->toBe(0);
});

it('adds a website to a client already here', function (): void {
    $client = Studio::client();

    claude(RegisterClientTool::class, ['contact_id' => $client->id, 'website' => ['url' => 'https://bellavista.test']])->assertOk();

    expect(Contact::query()->count())->toBe(1)->and(Website::query()->sole()->contact_id)->toBe($client->id);
    claude(RegisterClientTool::class, ['contact_id' => $client->id, 'website' => ['url' => 'https://bellavista.test/']])->assertHasErrors(['già registrato']);
});

it('stops at a client with the same name until told it is someone else', function (): void {
    Contact::factory()->company('Bar Sport Srl')->create();
    $arguments = ['contact' => ['kind' => 'company', 'business_name' => 'bar sport srl']];

    claude(RegisterClientTool::class, $arguments)->assertHasErrors(['Esiste già Bar Sport Srl']);
    claude(RegisterClientTool::class, [...$arguments, 'allow_homonym' => true])->assertOk();

    expect(Contact::query()->count())->toBe(2);
});

it('refuses a VAT number it cannot read instead of dropping it', function (): void {
    claude(RegisterClientTool::class, ['contact' => ['kind' => 'company', 'business_name' => 'Prova Srl', 'vat_number' => '123']])->assertHasErrors(['partita IVA']);

    expect(Contact::query()->count())->toBe(0);
});

it('wants either a new client or an existing one', function (): void {
    claude(RegisterClientTool::class, ['website' => ['url' => 'https://a.test']])->assertHasErrors(['non entrambi']);
});

// --- "oggi creiamo un preventivo"

it('writes a draft quote from the price list and free lines, without VAT for the flat-rate regime', function (): void {
    $client = Studio::client();
    $service = Service::factory()->create(['name' => 'Sito vetrina', 'description' => null, 'unit_price_cents' => 30000]);

    $data = claudeReads(CreateQuoteTool::class, [
        'contact_id' => $client->id,
        'subject' => 'Nuovo sito',
        'lines' => [['service_id' => $service->id], ['description' => 'Testi', 'quantity' => '2.5', 'unit_price' => '40.00']],
    ]);

    $quote = Quote::query()->sole();
    expect($quote->status->value)->toBe('draft')
        ->and($data['quote']['number'])->toBe('PRV 1/2026')
        ->and($data['quote']['total'])->toBe($quote->toData()->total->toDecimalString().' EUR')
        ->and($data['lines'][0]['description'])->toBe('Sito vetrina')
        ->and($data['lines'][0]['vat_percent'])->toStartWith('0')
        ->and($data['lines'][1]['net'])->toBe('100.00 EUR')
        ->and($quote->toData()->totals->total->cents)->toBeGreaterThanOrEqual(40000)
        ->and(AuditEntry::query()->where('action', 'quotes.quote.created')->exists())->toBeTrue();
});

it('charges VAT when the regime does', function (): void {
    Studio::configure(RegimeFiscale::Ordinario);

    $data = claudeReads(CreateQuoteTool::class, ['contact_id' => Studio::client()->id, 'subject' => 'Sito', 'lines' => [['description' => 'Sito', 'unit_price' => '100']]]);

    expect($data['quote']['total'])->toBe('122.00 EUR');
});

it('refuses an ambiguous price and a missing one', function (string $price, string $message): void {
    $line = array_filter(['description' => 'Sito', 'unit_price' => $price], fn (string $value): bool => $value !== '');

    claude(CreateQuoteTool::class, ['contact_id' => Studio::client()->id, 'subject' => 'Sito', 'lines' => [$line]])->assertHasErrors([$message]);
    expect(Quote::query()->count())->toBe(0);
})->with([['1.500', 'numero leggibile'], ['', 'unit_price']]);

// --- "segna che un cliente è in ritardo"

it('knows who is late, by how much and since when', function (): void {
    $client = Studio::client(['email' => 'conti@bellavista.test']);
    Studio::issued($client, [Studio::line('Canone', '50')], '2026-03-10', 30);
    Studio::issued($client, [Studio::line('Canone', '60')], '2026-05-10', 30);
    app(CreatePaymentRequest::class)->create(DraftInput::fromArray(['contact_id' => $client->id, 'lines' => [Studio::line('Acconto', '70')], 'payment_terms_days' => 10]), CarbonImmutable::parse('2026-05-01'));

    $data = claudeReads(LatePaymentsTool::class);

    expect($data['customers'])->toHaveCount(1)
        ->and($data['customers'][0]['email'])->toBe('conti@bellavista.test')
        ->and(array_column($data['customers'][0]['documents'], 'due_on'))->toBe(['2026-04-09', '2026-05-11'])
        ->and(array_column($data['customers'][0]['documents'], 'days_late'))->toBe([41, 9])
        ->and($data['total_outstanding'])->toBe('120.00 EUR');
});

it('does not chase an invoice a credit note cancelled', function (): void {
    $invoice = Studio::issued(Studio::client(), [Studio::line('Canone', '50')], '2026-03-10', 30);
    $note = app(CreateCreditNote::class)->create($invoice->id);

    expect(claudeReads(LatePaymentsTool::class)['customers'])->toHaveCount(1);

    app(IssueInvoice::class)->issue($note->id, CarbonImmutable::parse('2026-05-01'));

    expect(claudeReads(LatePaymentsTool::class)['customers'])->toBe([]);
});

// --- "segna questa fattura come saldata"

it('marks an invoice as paid and says it still has to be sent', function (): void {
    $invoice = Studio::issued(Studio::client(), [Studio::line('Sito', '50')], '2026-05-15');
    $account = Studio::account();

    $data = claudeReads(RecordPaymentTool::class, ['invoice_id' => $invoice->id, 'paid_on' => '2026-05-19', 'account_id' => $account->id]);

    expect($data['recorded'])->toBe('50.00 EUR')
        ->and($data['invoice']['outstanding'])->toBe('0.00 EUR')
        ->and($data['invoice']['days_left_to_send_to_sdi'])->toBe(7)
        ->and($data['sdi'])->toContain('dal portale')
        ->and(Movement::query()->sole()->occurred_on->toDateString())->toBe('2026-05-19')
        ->and(Invoice::query()->sole()->status->value)->toBe('issued');

    claude(RecordPaymentTool::class, ['invoice_id' => $invoice->id, 'paid_on' => '2026-05-19', 'account_id' => $account->id])->assertHasErrors(['già saldata']);
    expect(Movement::query()->count())->toBe(1);
});

it('records a partial payment once, unless it really came twice', function (): void {
    $invoice = Studio::issued(Studio::client(), [Studio::line('Sito', '50')], '2026-05-15');
    $arguments = ['invoice_id' => $invoice->id, 'paid_on' => '2026-05-19', 'account_id' => Studio::account()->id, 'amount' => '20.00'];

    claude(RecordPaymentTool::class, $arguments)->assertOk();
    claude(RecordPaymentTool::class, $arguments)->assertHasErrors(['stesso importo']);
    claude(RecordPaymentTool::class, [...$arguments, 'confirm_repeated' => true])->assertOk();

    expect(Invoice::query()->sole()->paid_cents)->toBe(4000);
});

it('refuses a draft, a future date, an unknown account and too much money', function (): void {
    $client = Studio::client();
    $draft = Studio::draft($client, [Studio::line('Sito', '50')]);
    $issued = Studio::issued($client, [Studio::line('Sito', '50')], '2026-05-15');
    $good = ['invoice_id' => $issued->id, 'paid_on' => '2026-05-19', 'account_id' => Studio::account()->id];

    claude(RecordPaymentTool::class, [...$good, 'invoice_id' => $draft->id])->assertHasErrors(['solo fatture emesse']);
    claude(RecordPaymentTool::class, [...$good, 'paid_on' => '2026-05-21'])->assertHasErrors(['data futura']);
    claude(RecordPaymentTool::class, [...$good, 'account_id' => 999])->assertHasErrors(['conto']);
    claude(RecordPaymentTool::class, [...$good, 'amount' => '50.01'])->assertHasErrors(['residuo']);

    expect(Movement::query()->count())->toBe(0);
});

// --- "dammi il report del mese"

it('reports the month and nothing around it', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-04-30 23:30'));
    $client = Studio::client();
    $april = Studio::issued($client, [Studio::line('Canone', '50')], '2026-04-30');

    $this->travelTo(CarbonImmutable::parse('2026-05-01 00:10'));
    Contact::factory()->company('Nuovo Cliente Srl')->create();
    Contact::factory()->supplier()->create();
    Studio::issued($client, [Studio::line('Canone', '60')], '2026-05-01');
    app(RecordPayment::class)->record($april->id, new PaymentInput($april->total, CarbonImmutable::parse('2026-05-01'), Studio::account()->id));
    claude(CreateQuoteTool::class, ['contact_id' => $client->id, 'subject' => 'Sito', 'lines' => [['description' => 'Sito', 'unit_price' => '70']]])->assertOk();

    $may = claudeReads(MonthlyReportTool::class, ['month' => '2026-05']);
    expect($may['cash']['income'])->toBe('50.00 EUR')
        ->and($may['invoiced_net_of_credit_notes'])->toBe('60.00 EUR')
        ->and($may['documents_issued'])->toHaveCount(1)
        ->and($may['quotes_written'])->toHaveCount(1)
        ->and($may['quotes_accepted'])->toBe([])
        ->and(array_column($may['new_clients'], 'name'))->toBe(['Nuovo Cliente Srl'])
        ->and($may['month_still_open'])->toBeTrue();

    $april = claudeReads(MonthlyReportTool::class, ['month' => '2026-04']);
    expect($april['cash']['income'])->toBe('0.00 EUR')
        ->and($april['invoiced_net_of_credit_notes'])->toBe('50.00 EUR')
        ->and($april['new_clients'])->toHaveCount(1)
        ->and($april['month_still_open'])->toBeFalse();

    claude(MonthlyReportTool::class, ['month' => 'maggio'])->assertHasErrors();
    expect(claudeReads(MonthlyReportTool::class)['from'])->toBe('2026-05-01');
});

// --- the reads the others lean on

it('finds clients, invoices, services and accounts', function (): void {
    $client = Studio::client();
    $invoice = Studio::issued($client, [Studio::line('Canone', '50')], '2026-05-01');
    Studio::draft($client, [Studio::line('Bozza', '10')]);
    $service = Service::factory()->create();
    $account = Studio::account();

    expect(claudeReads(SearchContactsTool::class, ['term' => 'bellavista'])['contacts'][0]['id'])->toBe($client->id)
        ->and(claudeReads(FindInvoicesTool::class, ['number' => (string) $invoice->numberText])['invoices'][0]['id'])->toBe($invoice->id)
        ->and(claudeReads(FindInvoicesTool::class, ['status' => 'draft'])['invoices'])->toHaveCount(1)
        ->and(claudeReads(FindInvoicesTool::class, ['contact_id' => $client->id])['invoices'])->toHaveCount(2)
        ->and(claudeReads(ListServicesTool::class)['services'][0]['id'])->toBe($service->id)
        ->and(claudeReads(ListAccountsTool::class)['accounts'][0]['id'])->toBe($account->id);

    $overview = claudeReads(ContactOverviewTool::class, ['contact_id' => $client->id]);
    expect($overview['contact']['name'])->toBe('Pasticceria Bellavista S.r.l.')->and($overview['latest_invoices'])->toHaveCount(2);
    claude(ContactOverviewTool::class, ['contact_id' => 999])->assertHasErrors(['non esiste']);
});
