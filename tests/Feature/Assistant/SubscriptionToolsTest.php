<?php

declare(strict_types=1);

use App\Modules\Assistant\Mcp\Tools\ActivityLogTool;
use App\Modules\Assistant\Mcp\Tools\ContactOverviewTool;
use App\Modules\Assistant\Mcp\Tools\ListAccountsTool;
use App\Modules\Assistant\Mcp\Tools\ListServicesTool;
use App\Modules\Assistant\Mcp\Tools\StartSubscriptionTool;
use App\Modules\Assistant\Mcp\Tools\StopSubscriptionTool;
use App\Modules\Assistant\Mcp\Tools\UpdateSubscriptionTool;
use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Audit\Enums\AuditChannel;
use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Catalog\Models\Service;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Invoicing\Enums\InvoiceStatus;
use App\Modules\Invoicing\Filament\Resources\RecurringInvoices\Pages\EditRecurringInvoice;
use App\Modules\Invoicing\Jobs\IssueDueRecurringInvoices;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\RecurringInvoice;
use App\Modules\Websites\Enums\WebsiteStatus;
use App\Modules\Websites\Models\Website;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Context;
use Livewire\Livewire;
use Tests\Feature\Invoicing\Studio;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-30 10:00'));
    Studio::configure();
    $this->client = Studio::client();
    $this->website = Website::factory()->create(['contact_id' => $this->client->id]);
    $this->service = Service::factory()->flatRate()->create(['name' => 'Canone e-commerce', 'description' => null, 'unit_price_cents' => 20_000]);
    $this->start = ['website_id' => $this->website->id, 'lines' => [['service_id' => $this->service->id]], 'frequency' => 'monthly', 'first_invoice_on' => '2027-01-01'];
});

it('starts a subscription in the future that only makes drafts', function (): void {
    $data = claudeReads(StartSubscriptionTool::class, $this->start);
    $schedule = RecurringInvoice::query()->sole();

    expect($data['subscription'])->toMatchArray(['net_per_invoice' => '200.00 EUR', 'next_invoice_on' => '2027-01-01', 'payment_terms_days' => 30, 'issues_by_itself' => false])
        ->and($data['subscription']['url'])->toEndWith("/admin/recurring-invoices/{$schedule->id}/edit")
        ->and($this->website->refresh()->subscription_id)->toBe($schedule->id)
        ->and($schedule->auto_issue)->toBeFalse()
        ->and(AuditEntry::query()->where('action', 'invoicing.recurring_invoice.created')->sole()->details)->toMatchArray(['net' => '200.00'])
        ->and(claudeReads(ContactOverviewTool::class, ['contact_id' => $this->client->id])['websites'][0]['subscription']['net_per_invoice'])->toBe('200.00 EUR');

    app(IssueDueRecurringInvoices::class)->run();
    expect(Invoice::query()->count())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2027-01-01 06:00'));
    app(IssueDueRecurringInvoices::class)->run();
    expect(Invoice::query()->sole()->status)->toBe(InvoiceStatus::Draft)
        ->and(Invoice::query()->sole()->number)->toBeNull()
        ->and($schedule->refresh()->next_issue_on->toDateString())->toBe('2027-02-01');
});

it('refuses a second subscription, an inactive website and an old start', function (): void {
    claude(StartSubscriptionTool::class, [...$this->start, 'first_invoice_on' => '2026-11-30'])->assertHasErrors(['mese già passato']);
    claude(StartSubscriptionTool::class, [...$this->start, 'website_id' => 999])->assertHasErrors(['non esiste']);

    $this->website->forceFill(['status' => WebsiteStatus::Suspended])->save();
    claude(StartSubscriptionTool::class, $this->start)->assertHasErrors(['non è attivo']);
    $this->website->forceFill(['status' => WebsiteStatus::Active])->save();

    claude(StartSubscriptionTool::class, [...$this->start, 'first_invoice_on' => '2026-12-01'])->assertOk();
    claude(StartSubscriptionTool::class, $this->start)->assertHasErrors(['ha già un canone']);
    expect(RecurringInvoice::query()->count())->toBe(1);
});

it('corrects a subscription from the next invoice on', function (): void {
    claude(StartSubscriptionTool::class, $this->start)->assertOk();

    $moved = claudeReads(UpdateSubscriptionTool::class, ['website_id' => $this->website->id, 'first_invoice_on' => '2027-01-15', 'frequency' => 'quarterly']);
    expect(array_column($moved['changes'], 'field'))->toBe(['frequency', 'first_invoice_on'])->and($moved['subscription']['next_invoice_on'])->toBe('2027-01-15');

    $this->travelTo(CarbonImmutable::parse('2027-01-15 06:00'));
    app(IssueDueRecurringInvoices::class)->run();

    $priced = claudeReads(UpdateSubscriptionTool::class, ['website_id' => $this->website->id, 'lines' => [['service_id' => $this->service->id, 'unit_price' => '250']]]);
    expect($priced['changes'][0])->toBe(['field' => 'net', 'before' => '200.00', 'after' => '250.00'])
        ->and($priced['subscription']['next_invoice_on'])->toBe('2027-04-15')
        ->and(Invoice::query()->sole()->lineInputs()[0]->unitPrice->cents)->toBe(20_000)
        ->and(AuditEntry::query()->where('action', 'invoicing.recurring_invoice.updated')->latest('id')->first()?->details)->toMatchArray(['net_before' => '200.00', 'net_after' => '250.00']);

    claude(UpdateSubscriptionTool::class, ['website_id' => $this->website->id, 'frequency' => 'monthly'])->assertHasErrors(['fermalo e avviane uno nuovo']);
});

it('leaves a subscription that issues by itself to the panel', function (): void {
    claude(StartSubscriptionTool::class, $this->start)->assertOk();
    RecurringInvoice::query()->sole()->forceFill(['auto_issue' => true])->save();

    claude(UpdateSubscriptionTool::class, ['website_id' => $this->website->id, 'payment_terms_days' => 0])->assertHasErrors(['emette le fatture da solo']);
});

it('stops a subscription and lets a new one start', function (): void {
    claude(StopSubscriptionTool::class, ['website_id' => $this->website->id])->assertHasErrors(['non ha un canone']);
    claude(UpdateSubscriptionTool::class, ['website_id' => $this->website->id])->assertHasErrors(['non ha un canone']);
    claude(StartSubscriptionTool::class, $this->start)->assertOk();

    $stopped = claudeReads(StopSubscriptionTool::class, ['website_id' => $this->website->id]);
    expect($stopped['stopped_subscription']['is_active'])->toBeFalse()->and($stopped['stopped_subscription']['next_invoice_on'])->toBeNull()
        ->and($this->website->refresh()->subscription_id)->toBeNull()
        ->and(AuditEntry::query()->where('action', 'invoicing.recurring_invoice.stopped')->count())->toBe(1);

    claude(StartSubscriptionTool::class, $this->start)->assertOk();
});

it('edits a schedule from the panel through the same use case', function (): void {
    claude(StartSubscriptionTool::class, $this->start)->assertOk();
    $schedule = RecurringInvoice::query()->sole();
    signInAsOwner();

    Livewire::test(EditRecurringInvoice::class, ['record' => $schedule->id])
        ->fillForm(['started_on' => '2027-01-10', 'is_active' => false])->call('save')->assertHasNoFormErrors();

    expect($schedule->refresh()->next_issue_on->toDateString())->toBe('2027-01-10')->and($schedule->is_active)->toBeFalse()
        ->and($schedule->lineInputs()[0]->unitPrice->cents)->toBe(20_000)
        ->and(AuditEntry::query()->where('action', 'invoicing.recurring_invoice.updated')->count())->toBe(1);
});

it('reads the audit trail by period, contact and channel', function (): void {
    $record = app(RecordAuditEntry::class);
    $stranger = Contact::factory()->create();
    AuditEntry::query()->delete();

    $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00'));
    $record->record('old.entry', $this->client->toData()->reference());
    $this->travelTo(CarbonImmutable::parse('2026-12-30 23:30'));
    $record->record('other.entry', $stranger->toData()->reference());
    Studio::draft($this->client, [Studio::line('Canone', '50')]);
    Context::add(AuditChannel::CONTEXT_KEY, AuditChannel::Assistant->value);
    $record->record('website.entry', $this->website->toData()->reference(), ['name' => 'Sito']);
    Context::forget(AuditChannel::CONTEXT_KEY);

    $actions = fn (array $arguments): array => array_column(claudeReads(ActivityLogTool::class, $arguments)['entries'], 'action');
    expect($actions([]))->toBe(['website.entry', 'invoicing.draft.created', 'other.entry'])
        ->and($actions(['contact_id' => $this->client->id]))->toBe(['website.entry', 'invoicing.draft.created'])
        ->and($actions(['contact_id' => $this->client->id, 'from' => '2026-12-10', 'to' => '2026-12-10']))->toBe(['old.entry'])
        ->and($actions(['only_claude' => true]))->toBe(['website.entry']);

    $entry = claudeReads(ActivityLogTool::class, ['only_claude' => true])['entries'][0];
    expect($entry)->toMatchArray(['at' => '2026-12-30 23:30', 'by' => 'titolare, con Claude', 'details' => ['name' => 'Sito']])
        ->and($entry['url'])->toEndWith("/admin/websites/{$this->website->id}");

    claude(ActivityLogTool::class, ['from' => '2026-12-31'])->assertHasErrors(['finisce prima']);
    claude(ActivityLogTool::class, ['contact_id' => 999])->assertHasErrors(['non esiste']);
});

it('links accounts and services to their pages', function (): void {
    $account = Studio::account();

    expect(claudeReads(ListAccountsTool::class)['accounts'][0]['url'])->toEndWith("/admin/cash/accounts/{$account->id}/edit")
        ->and(claudeReads(ListServicesTool::class)['services'][0]['url'])->toEndWith('/admin/catalog');
});
