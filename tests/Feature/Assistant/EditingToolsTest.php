<?php

declare(strict_types=1);

use App\Kernel\Money\Money;
use App\Kernel\Reference;
use App\Modules\Assistant\Mcp\Tools\ListAccountsTool;
use App\Modules\Assistant\Mcp\Tools\ListExpensesTool;
use App\Modules\Assistant\Mcp\Tools\ListIncomeTool;
use App\Modules\Assistant\Mcp\Tools\ListServicesTool;
use App\Modules\Assistant\Mcp\Tools\MonthlyReportTool;
use App\Modules\Assistant\Mcp\Tools\SaveAccountTool;
use App\Modules\Assistant\Mcp\Tools\SaveExpenseTool;
use App\Modules\Assistant\Mcp\Tools\SaveIncomeTool;
use App\Modules\Assistant\Mcp\Tools\SaveInvoiceDraftTool;
use App\Modules\Assistant\Mcp\Tools\SaveServiceTool;
use App\Modules\Assistant\Mcp\Tools\UpdateClientTool;
use App\Modules\Assistant\Mcp\Tools\UpdateDomainTool;
use App\Modules\Assistant\Mcp\Tools\UpdateQuoteTool;
use App\Modules\Assistant\Mcp\Tools\UpdateWebsiteTool;
use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Cash\Actions\RecordMovement;
use App\Modules\Cash\Data\MovementInput;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Models\Account;
use App\Modules\Cash\Models\Category;
use App\Modules\Cash\Models\Movement;
use App\Modules\Catalog\Models\Service;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Domains\Models\Domain;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Quotes\Actions\CreateQuote;
use App\Modules\Quotes\Data\QuoteInput;
use App\Modules\Quotes\Enums\QuoteStatus;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Settings\Enums\RegimeFiscale;
use App\Modules\Websites\Models\Website;
use Carbon\CarbonImmutable;
use Tests\Feature\Invoicing\Studio;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-05-20 10:00'));
    Studio::configure();
});

/**
 * @return list<string>
 */
function audited(): array
{
    return AuditEntry::query()->orderBy('id')->pluck('action')->all();
}

// --- accounts

it('opens an account and corrects it, keeping what was not mentioned', function (): void {
    $created = claudeReads(SaveAccountTool::class, ['name' => 'Conto Banca', 'type' => 'bank', 'opening_balance' => '1250,50', 'opened_on' => '2026-01-01', 'iban' => 'it60 x054 2811 1010 0000 0123 456']);
    $id = $created['account']['id'];
    expect($created['created'])->toBeTrue()->and($created['account']['balance'])->toBe('1250.50 EUR')->and($created['account']['iban'])->toBe('IT60X0542811101000000123456');

    $edited = claudeReads(SaveAccountTool::class, ['account_id' => $id, 'opening_balance' => '-20']);
    expect($edited['changes'])->toBe([['field' => 'opening_balance', 'before' => '1250.50', 'after' => '-20.00']])
        ->and(Account::query()->sole()->name)->toBe('Conto Banca')
        ->and(Account::query()->sole()->iban)->toBe('IT60X0542811101000000123456')
        ->and(array_slice(audited(), -2))->toBe(['cash.account.created', 'cash.account.updated']);

    claude(SaveAccountTool::class, ['account_id' => $id, 'is_active' => false])->assertOk();
    expect(claudeReads(ListAccountsTool::class)['accounts'])->toBe([])
        ->and(claudeReads(ListAccountsTool::class, ['include_inactive' => true])['accounts'][0]['id'])->toBe($id);
});

it('refuses an account that would be wrong', function (array $arguments, string $message): void {
    $account = Account::factory()->create(['name' => 'Banca', 'opened_on' => '2026-01-01']);
    Movement::factory()->for($account)->create(['occurred_on' => '2026-02-01']);

    claude(SaveAccountTool::class, $arguments + ['name' => 'Altro', 'type' => 'bank', 'opening_balance' => '0', 'opened_on' => '2026-01-01'])->assertHasErrors([$message]);
    expect(Account::query()->count())->toBe(1);
})->with([
    'same name' => [['name' => ' banca '], 'Esiste già un conto'],
    'wrong IBAN' => [['iban' => 'IT61X0542811101000000123456'], 'IBAN non è valido'],
    'ambiguous balance' => [['opening_balance' => '1.500'], 'non è un numero leggibile'],
    'unknown id' => [['account_id' => 999], 'Questo conto non esiste'],
]);

it('does not open an account after its first movement', function (): void {
    $account = Account::factory()->create(['opened_on' => '2026-01-01']);
    Movement::factory()->for($account)->create(['occurred_on' => '2026-02-01']);

    claude(SaveAccountTool::class, ['account_id' => $account->id, 'opened_on' => '2026-02-02'])->assertHasErrors(['già movimenti dal 01/02/2026']);
    claude(SaveAccountTool::class, ['account_id' => $account->id, 'opened_on' => '2026-02-01'])->assertOk();
});

// --- the listino

it('adds a service with the regime\'s VAT and changes only its price', function (): void {
    $id = claudeReads(SaveServiceTool::class, ['name' => 'Hosting', 'unit_price' => '24', 'cadence' => 'monthly', 'description' => 'Backup compresi'])['service']['id'];
    $service = Service::query()->sole();
    expect($service->vat_basis_points)->toBe(0)->and($service->natura?->value)->toBe('N2.2')->and($service->cadence?->value)->toBe('monthly')->and($service->sort)->toBe(1);

    $edited = claudeReads(SaveServiceTool::class, ['service_id' => $id, 'unit_price' => '29.00', 'description' => '']);
    expect($edited['changes'])->toBe([
        ['field' => 'description', 'before' => 'Backup compresi', 'after' => null],
        ['field' => 'unit_price', 'before' => '24.00', 'after' => '29.00'],
    ])->and(AuditEntry::query()->where('action', 'catalog.service.updated')->sole()->details)->toMatchArray(['price_before' => '24.00', 'price_after' => '29.00']);

    claude(SaveServiceTool::class, ['service_id' => $id, 'cadence' => 'once'])->assertOk();
    expect($service->refresh()->cadence)->toBeNull();

    claude(SaveServiceTool::class, ['name' => 'hosting', 'unit_price' => '10'])->assertHasErrors(['già un servizio']);
    claude(SaveServiceTool::class, ['name' => 'Senza prezzo'])->assertHasErrors(['serve quando si crea']);
    claude(SaveServiceTool::class, ['service_id' => $id, 'is_active' => false])->assertOk();
    expect(claudeReads(ListServicesTool::class)['services'])->toBe([])
        ->and(claudeReads(ListServicesTool::class, ['include_inactive' => true])['services'])->toHaveCount(1);
});

it('gives a service ordinary VAT when the studio charges it', function (): void {
    Studio::configure(RegimeFiscale::Ordinario);
    claude(SaveServiceTool::class, ['name' => 'Consulenza', 'unit_price' => '80'])->assertOk();

    expect(Service::query()->sole()->vat_basis_points)->toBe(2200)->and(Service::query()->sole()->natura)->toBeNull();
});

// --- clients, websites, domains

it('corrects a client without touching the rest', function (): void {
    $client = Studio::client(['email_consent' => true, 'roles' => ['client', 'supplier'], 'notes' => 'Chiamare al mattino', 'code' => 'PBE', 'phone' => '02 111']);

    $edited = claudeReads(UpdateClientTool::class, ['contact_id' => $client->id, 'pec' => 'Bellavista@PEC.test', 'phone' => '']);
    $client->refresh();
    expect($edited['changes'])->toBe([
        ['field' => 'phone', 'before' => '02 111', 'after' => null],
        ['field' => 'pec', 'before' => null, 'after' => 'bellavista@pec.test'],
    ])->and($client->email_consent)->toBeTrue()
        ->and($client->roles)->toBe(['client', 'supplier'])
        ->and($client->notes)->toBe('Chiamare al mattino')
        ->and($client->vat_number)->toBe('04827193048')
        ->and($client->street)->toBe('Via Manzoni')
        ->and($edited['missing_for_invoicing'])->toBe([]);

    claude(UpdateClientTool::class, ['contact_id' => $client->id, 'vat_number' => '123'])->assertHasErrors(['partita IVA']);
    claude(UpdateClientTool::class, ['contact_id' => 999, 'phone' => '1'])->assertHasErrors(['non esiste']);
    expect($client->refresh()->vat_number)->toBe('04827193048');
});

it('keeps the country of a foreign client', function (): void {
    $client = Studio::client(['vat_country' => 'DE', 'vat_number' => '136695976', 'country' => 'DE']);
    claude(UpdateClientTool::class, ['contact_id' => $client->id, 'notes' => 'Berlino'])->assertOk();

    expect($client->refresh()->vat_country)->toBe('DE')->and($client->country)->toBe('DE');
});

it('corrects a website and records it', function (): void {
    $client = Studio::client();
    $account = Studio::account();
    $website = Website::factory()->create(['contact_id' => $client->id, 'name' => 'Vetrina', 'url' => 'https://vetrina.test', 'host' => 'vetrina.test', 'notes' => 'WordPress']);
    Website::factory()->create(['contact_id' => $client->id, 'url' => 'https://altro.test', 'host' => 'altro.test']);

    claudeReads(UpdateWebsiteTool::class, ['website_id' => $website->id, 'hosting_provider' => 'Contabo', 'hosting_cost' => '60', 'hosting_renews_on' => '2027-01-10', 'hosting_frequency' => 'yearly', 'hosting_account_id' => $account->id]);
    $website->refresh();
    expect($website->hosting_cost_cents)->toBe(6000)->and($website->notes)->toBe('WordPress')->and($website->name)->toBe('Vetrina')
        ->and($website->hosting_account_id)->toBe($account->id)
        ->and(audited())->toContain('websites.website.updated');

    $cleared = claudeReads(UpdateWebsiteTool::class, ['website_id' => $website->id, 'hosting_account_id' => 0, 'uptime_enabled' => false]);
    expect(array_column($cleared['changes'], 'field'))->toBe(['hosting_account_id', 'uptime_enabled'])->and($website->refresh()->hosting_account_id)->toBeNull();

    claude(UpdateWebsiteTool::class, ['website_id' => $website->id, 'url' => 'https://altro.test/'])->assertHasErrors(['già registrato']);
    claude(UpdateWebsiteTool::class, ['website_id' => $website->id, 'url' => 'altro'])->assertHasErrors(['indirizzo completo']);
});

it('corrects a domain and links it only to a website of the same client', function (): void {
    $client = Studio::client();
    $website = Website::factory()->create(['contact_id' => $client->id]);
    $stranger = Website::factory()->create(['contact_id' => Contact::factory()->create()->id]);
    $domain = Domain::factory()->create(['contact_id' => $client->id, 'name' => 'prova.test', 'expires_on' => '2026-06-01', 'renewal_cost_cents' => 1250]);

    $edited = claudeReads(UpdateDomainTool::class, ['domain_id' => $domain->id, 'expires_on' => '2027-06-01', 'website_id' => $website->id]);
    $domain->refresh();
    expect($domain->expires_on->toDateString())->toBe('2027-06-01')->and($domain->website_id)->toBe($website->id)->and($domain->renewal_cost_cents)->toBe(1250)
        ->and($edited['changes'][1])->toBe(['field' => 'expires_on', 'before' => '2026-06-01', 'after' => '2027-06-01'])
        ->and(AuditEntry::query()->where('action', 'domains.domain.updated')->sole()->details)->toMatchArray(['expires_on_before' => '2026-06-01', 'expires_on_after' => '2027-06-01']);

    claude(UpdateDomainTool::class, ['domain_id' => $domain->id, 'website_id' => $stranger->id])->assertHasErrors(['altro cliente']);
    claude(UpdateDomainTool::class, ['domain_id' => $domain->id, 'account_id' => 999])->assertHasErrors(['conto non esiste']);
    claude(UpdateDomainTool::class, ['domain_id' => $domain->id, 'expires_on' => '', 'registrar' => 'Registro'])->assertOk();
    expect($domain->refresh()->expires_on->toDateString())->toBe('2027-06-01');
});

// --- drafts

it('reworks a draft quote and leaves a sent one alone', function (): void {
    $quote = app(CreateQuote::class)->create(QuoteInput::fromArray(['contact_id' => Studio::client()->id, 'subject' => 'Sito', 'notes' => 'Prima', 'valid_until' => '2026-07-01', 'lines' => [Studio::line('Sito', '1000')]]));

    $edited = claudeReads(UpdateQuoteTool::class, ['quote_id' => $quote->id, 'lines' => [['description' => 'Sito', 'unit_price' => '1200']]]);
    expect($edited['total_before'])->toBe('1000.00 EUR')->and($edited['quote']['total'])->toBe('1200.00 EUR')
        ->and($edited['quote']['subject'])->toBe('Sito')->and($edited['quote']['valid_until'])->toBe('2026-07-01')
        ->and(Quote::query()->sole()->notes)->toBe('Prima')
        ->and(audited())->toContain('quotes.quote.updated');

    claude(UpdateQuoteTool::class, ['quote_id' => $quote->id, 'subject' => 'Sito nuovo'])->assertOk();
    expect(Quote::query()->sole()->total_cents)->toBe(120_000);

    Quote::query()->sole()->forceFill(['status' => QuoteStatus::Sent])->save();
    claude(UpdateQuoteTool::class, ['quote_id' => $quote->id, 'subject' => 'Altro'])->assertHasErrors(['non è più in bozza']);
});

it('prepares an invoice without a number and corrects it', function (): void {
    $client = Studio::client();
    $service = Service::factory()->flatRate()->create(['name' => 'Canone', 'description' => null, 'unit_price_cents' => 10_000]);

    $created = claudeReads(SaveInvoiceDraftTool::class, ['contact_id' => $client->id, 'lines' => [['service_id' => $service->id]], 'notes' => 'Maggio']);
    $id = $created['invoice']['id'];
    expect($created['invoice']['number'] ?? null)->toBeNull()->and($created['invoice']['status'])->toBe('Bozza')
        ->and($created['invoice']['lines'][0]['net'])->toBe('100.00 EUR')
        ->and($created['invoice']['total'])->toStartWith('10')
        ->and($created['invoice']['payment_terms_days'])->toBe(30);

    claude(SaveInvoiceDraftTool::class, ['contact_id' => $client->id, 'lines' => [['service_id' => $service->id]]])->assertHasErrors(["bozza con le stesse righe per questo cliente (id {$id})"]);

    claude(SaveInvoiceDraftTool::class, ['invoice_id' => $id, 'payment_terms_days' => 0])->assertOk();
    $invoice = Invoice::query()->sole();
    expect($invoice->payment_terms_days)->toBe(0)->and($invoice->notes)->toBe('Maggio')->and($invoice->lineInputs()[0]->description)->toBe('Canone')
        ->and($invoice->number)->toBeNull()
        ->and(audited())->toContain('invoicing.draft.created', 'invoicing.draft.updated')->not->toContain('invoicing.invoice.issued');
});

it('never changes an issued or a rejected invoice', function (string $status): void {
    $invoice = Studio::issued(Studio::client(), [Studio::line('Canone', '50')], '2026-05-01');
    Invoice::query()->whereKey($invoice->id)->update(['status' => $status]);

    claude(SaveInvoiceDraftTool::class, ['invoice_id' => $invoice->id, 'notes' => 'Cambiata'])->assertHasErrors(['non è una bozza']);
    expect(Invoice::query()->sole()->notes)->toBeNull();
})->with(['issued', 'rejected', 'delivered']);

// --- expenses

it('records an expense with a new category, corrects it and lists it', function (): void {
    $account = Studio::account();

    $created = claudeReads(SaveExpenseTool::class, ['description' => 'Licenza editor', 'amount' => '49,90', 'occurred_on' => '2026-05-10', 'account_id' => $account->id, 'new_category' => 'Software']);
    expect($created['expense']['category'])->toBe('Software')->and($created['account_balance'])->toBe('-49.90 EUR')
        ->and(claudeReads(ListAccountsTool::class)['expense_categories'])->toBe([['id' => Category::query()->sole()->id, 'name' => 'Software']])
        ->and(audited())->toContain('cash.category.created', 'cash.movement.recorded');

    $edited = claudeReads(SaveExpenseTool::class, ['expense_id' => $created['expense']['id'], 'amount' => '59.90']);
    expect($edited['changes'])->toBe([['field' => 'amount', 'before' => '49.90', 'after' => '59.90']])->and(Movement::query()->sole()->category_id)->not->toBeNull();

    Movement::factory()->for($account)->create(['occurred_on' => '2026-04-30']);
    expect(claudeReads(ListExpensesTool::class)['expenses'])->toHaveCount(1)
        ->and(claudeReads(ListExpensesTool::class, ['from' => '2026-05-10', 'to' => '2026-05-10'])['expenses'][0]['amount'])->toBe('59.90 EUR');
});

it('refuses an expense twice, in the future, or one that belongs to a document', function (): void {
    $account = Studio::account();
    $expense = ['description' => 'Treno', 'amount' => '30', 'occurred_on' => '2026-05-10', 'account_id' => $account->id];
    claude(SaveExpenseTool::class, $expense)->assertOk();

    claude(SaveExpenseTool::class, [...$expense, 'new_category' => 'Viaggi'])->assertHasErrors(['già una spesa']);
    expect(Category::query()->count())->toBe(0); // all of it or nothing
    claude(SaveExpenseTool::class, [...$expense, 'confirm_repeated' => true])->assertOk();
    claude(SaveExpenseTool::class, [...$expense, 'occurred_on' => '2026-05-21'])->assertHasErrors(['data futura']);
    claude(SaveExpenseTool::class, [...$expense, 'amount' => '31', 'contact_id' => 999])->assertHasErrors(['contatto non esiste']);

    $renewal = app(RecordMovement::class)->record(new MovementInput($account->id, Direction::Out, Money::fromDecimal('12'), CarbonImmutable::parse('2026-05-01'), 'Rinnovo', allocation: Reference::to('domain', 1)));
    $income = app(RecordMovement::class)->record(new MovementInput($account->id, Direction::In, Money::fromDecimal('12'), CarbonImmutable::parse('2026-05-01'), 'Incasso'));
    claude(SaveExpenseTool::class, ['expense_id' => $renewal->id, 'amount' => '1'])->assertHasErrors(['appartiene a un rinnovo']);
    claude(SaveExpenseTool::class, ['expense_id' => $income->id, 'amount' => '1'])->assertHasErrors(['Questa spesa non esiste']);
});

// --- income without an invoice

it('records simple income from a client, corrects it and lists it', function (): void {
    $account = Studio::account();
    $client = Studio::client();

    $created = claudeReads(SaveIncomeTool::class, ['description' => 'Canone maggio', 'amount' => '200', 'occurred_on' => '2026-05-02', 'account_id' => $account->id, 'contact_id' => $client->id, 'new_category' => 'Canoni']);
    $movement = Movement::query()->sole();
    expect($created['income']['category'])->toBe('Canoni')->and($created['account_balance'])->toBe('200.00 EUR')
        ->and($movement->direction)->toBe(Direction::In)->and($movement->contact_id)->toBe($client->id)->and($movement->is_taxable)->toBeTrue()
        ->and(Invoice::query()->count())->toBe(0)
        ->and(claudeReads(ListAccountsTool::class)['income_categories'])->toHaveCount(1)
        ->and(claudeReads(MonthlyReportTool::class, ['month' => '2026-05'])['cash']['income'])->toBe('200.00 EUR');

    $edited = claudeReads(SaveIncomeTool::class, ['income_id' => $movement->id, 'counts_as_revenue' => false]);
    expect($edited['changes'])->toBe([['field' => 'counts_as_revenue', 'before' => 'sì', 'after' => 'no']])->and($movement->refresh()->amount_cents)->toBe(20_000);

    expect(claudeReads(ListIncomeTool::class)['income'])->toHaveCount(1)->and(claudeReads(ListExpensesTool::class)['expenses'])->toBe([]);
    claude(SaveExpenseTool::class, ['expense_id' => $movement->id, 'amount' => '1'])->assertHasErrors(['Questa spesa non esiste']);
    claude(SaveIncomeTool::class, ['description' => 'Giugno', 'amount' => '200', 'occurred_on' => '2026-06-02', 'account_id' => $account->id])->assertHasErrors(['data futura']);
});

it('sends the money of an open invoice to record_payment', function (): void {
    $account = Studio::account();
    $client = Studio::client();
    $invoice = Studio::issued($client, [Studio::line('Canone', '50')], '2026-05-01');
    $income = ['description' => 'Bonifico', 'amount' => '50', 'occurred_on' => '2026-05-10', 'account_id' => $account->id, 'contact_id' => $client->id];

    claude(SaveIncomeTool::class, $income)->assertHasErrors(["(id {$invoice->id}) è da incassare"]);
    expect(Movement::query()->count())->toBe(0);
    claude(SaveIncomeTool::class, [...$income, 'not_for_invoice' => true])->assertOk();
});
