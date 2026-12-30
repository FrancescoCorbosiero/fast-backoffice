<?php

declare(strict_types=1);

use App\Modules\Assistant\Mcp\Tools\InvoicesToIssueTool;
use App\Modules\Assistant\Mcp\Tools\ListIncomeTool;
use App\Modules\Assistant\Mcp\Tools\MarkIncomeInvoicedTool;
use App\Modules\Assistant\Mcp\Tools\SaveIncomeTool;
use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Cash\Actions\DeleteMovement;
use App\Modules\Cash\Models\Movement;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Invoicing\Actions\ConvertPaymentRequest;
use App\Modules\Invoicing\Actions\CreatePaymentRequest;
use App\Modules\Invoicing\Actions\MarkIncomeInvoiced;
use App\Modules\Invoicing\Actions\PayPaymentRequest;
use App\Modules\Invoicing\Actions\RecordPayment;
use App\Modules\Invoicing\Actions\ReopenIncomeInvoicing;
use App\Modules\Invoicing\Data\DraftInput;
use App\Modules\Invoicing\Data\IncomeInvoicingInput;
use App\Modules\Invoicing\Data\PaymentInput;
use App\Modules\Invoicing\Data\PendingInvoice;
use App\Modules\Invoicing\Enums\IncomeOutcome;
use App\Modules\Invoicing\Filament\Pages\InvoicesToIssuePage;
use App\Modules\Invoicing\Filament\Widgets\ContactInvoicesTable;
use App\Modules\Invoicing\Filament\Widgets\InvoicesToIssueWidget;
use App\Modules\Invoicing\Filament\Widgets\InvoicingOverviewWidget;
use App\Modules\Invoicing\Models\IncomeInvoicing;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Queries\PendingInvoices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Invoicing\Studio;

beforeEach(function (): void {
    Studio::configure();
    $this->travelTo('2026-03-15');
});

function income(string $on, ?Contact $client = null, int $cents = 20_000, string $description = 'Canone'): Movement
{
    return Movement::factory()->in($cents, $on)->create(['contact_id' => $client?->id, 'description' => $description]);
}

/**
 * @return list<string>
 */
function pendingReferences(): array
{
    return array_map(fn (PendingInvoice $pending): string => $pending->reference->toString(), app(PendingInvoices::class)->all());
}

function markIssued(Movement $income, string $number, string $on = '2026-03-10', bool $shares = false): void
{
    app(MarkIncomeInvoiced::class)->mark([$income->id], IncomeInvoicingInput::issued($number, CarbonImmutable::parse($on), $shares));
}

it('lists what still needs an invoice, the closest deadline first, and nothing else', function (): void {
    $client = Studio::client();
    $account = Studio::account();
    $late = income('2026-03-01', $client);
    $noClient = income('2026-03-12');
    Movement::factory()->out(5_000)->create();
    Movement::factory()->in(5_000)->create(['is_taxable' => false]);

    // An invoice of the app: to send, and its payment is not income to invoice.
    $invoice = Studio::issued($client, [Studio::line('Sito', '100')], '2026-03-05');
    app(RecordPayment::class)->record($invoice->id, PaymentInput::fromArray(['amount' => '100', 'paid_on' => '2026-03-05', 'account_id' => $account->id]));

    // A paid request is income whose invoice is still to issue.
    $request = app(CreatePaymentRequest::class)->create(DraftInput::fromArray(['contact_id' => $client->id, 'lines' => [Studio::line('Acconto', '300')]]));
    app(PayPaymentRequest::class)->pay($request->id, PaymentInput::fromArray(['amount' => '300', 'paid_on' => '2026-03-08', 'account_id' => $account->id]));
    $deposit = Movement::query()->where('allocation', $request->reference()->toString())->sole();

    expect(pendingReferences())->toBe(["cash_movement:{$late->id}", "invoice:{$invoice->id}", "cash_movement:{$deposit->id}", "cash_movement:{$noClient->id}"]);

    $first = app(PendingInvoices::class)->all()[0];
    expect($first->customerName)->toBe('Pasticceria Bellavista S.r.l.')
        ->and($first->deadline()->toDateString())->toBe('2026-03-13')
        ->and($first->daysLeft(CarbonImmutable::today()))->toBe(-2)
        ->and($first->countdown(CarbonImmutable::today()))->toBe('in ritardo di 2 giorni');

    app(ConvertPaymentRequest::class)->convert($request->id);
    expect(pendingReferences())->not->toContain("cash_movement:{$deposit->id}");
});

it('counts twelve days across the year\'s end, weekends and holidays included', function (): void {
    income('2026-12-26');
    $pending = app(PendingInvoices::class)->all()[0];

    expect($pending->deadline()->toDateString())->toBe('2027-01-07')
        ->and($pending->countdown(CarbonImmutable::parse('2027-01-06 23:00')))->toBe('manca un giorno')
        ->and($pending->countdown(CarbonImmutable::parse('2027-01-07 23:00')))->toBe('scade oggi')
        ->and($pending->countdown(CarbonImmutable::parse('2027-01-08')))->toBe('in ritardo di un giorno');
});

it('marks the invoice issued on the portal, corrects it, takes it back, and keeps the trail', function (): void {
    $income = income('2026-03-10', Studio::client());

    markIssued($income, ' 7/2026 ');
    expect(pendingReferences())->toBe([])->and(Invoice::query()->count())->toBe(0)
        ->and(IncomeInvoicing::query()->sole()->toData())->number->toBe('7/2026')->outcome->toBe(IncomeOutcome::Issued);

    markIssued($income, '8/2026');
    app(ReopenIncomeInvoicing::class)->reopen($income->id);
    app(ReopenIncomeInvoicing::class)->reopen($income->id); // nothing left to take back
    expect(pendingReferences())->toHaveCount(1);

    $entries = AuditEntry::query()->where('subject', "cash_movement:{$income->id}")->orderBy('id')->get();
    expect($entries->pluck('action')->all())->toBe(['invoicing.income.issued', 'invoicing.income.issued', 'invoicing.income.reopened'])
        ->and($entries[1]->toData()->details['before'])->toMatchArray(['number' => '7/2026']);
});

it('refuses an outcome that would hide income without an invoice', function (): void {
    $client = Studio::client();
    $march = income('2026-03-10', $client);
    $april = income('2026-03-11', $client);
    $other = income('2026-03-11', Contact::factory()->create());
    $mark = app(MarkIncomeInvoiced::class);
    markIssued($march, '7/2026');

    expect(fn () => markIssued($april, '7/2026'))->toThrow(ValidationException::class, 'è già segnata per')
        ->and(fn () => markIssued($other, '7/2026', shares: true))->toThrow(ValidationException::class, 'un altro cliente')
        ->and(fn () => $mark->mark([$april->id, $other->id], IncomeInvoicingInput::issued('9', CarbonImmutable::today())))->toThrow(ValidationException::class, 'clienti diversi')
        ->and(fn () => markIssued($april, 'senza numero'))->toThrow(ValidationException::class, 'almeno una cifra')
        ->and(fn () => markIssued($april, '8', '2026-03-16'))->toThrow(ValidationException::class, 'futura')
        ->and(fn () => $mark->mark([$april->id], IncomeInvoicingInput::notDue(' ')))->toThrow(ValidationException::class, 'motivo')
        ->and(fn () => $mark->mark([999], IncomeInvoicingInput::notDue('x')))->toThrow(ValidationException::class, 'non esiste')
        ->and(fn () => $mark->mark([Movement::factory()->out(100)->create()->id], IncomeInvoicingInput::notDue('x')))->toThrow(ValidationException::class, 'non è un\'entrata da fatturare')
        ->and(IncomeInvoicing::query()->count())->toBe(1);

    markIssued($april, '7/2026', shares: true);
    markIssued($other, '7/2025', '2025-12-31');
    expect(pendingReferences())->toBe([]);
});

it('does not issue in the app what was issued on the portal', function (): void {
    $account = Studio::account();
    $request = app(CreatePaymentRequest::class)->create(DraftInput::fromArray(['contact_id' => Studio::client()->id, 'lines' => [Studio::line('Acconto', '300')]]));
    app(PayPaymentRequest::class)->pay($request->id, PaymentInput::fromArray(['amount' => '300', 'paid_on' => '2026-03-08', 'account_id' => $account->id]));
    markIssued(Movement::query()->sole(), '7/2026');

    expect(fn () => app(ConvertPaymentRequest::class)->convert($request->id))->toThrow(ValidationException::class, 'risulta già la fattura 7/2026')
        ->and(Invoice::query()->count())->toBe(0);
});

it('forgets the outcome with the income it belongs to', function (): void {
    $income = income('2026-03-10');
    markIssued($income, '7');
    app(DeleteMovement::class)->delete($income->id);

    expect(IncomeInvoicing::query()->count())->toBe(0)->and(app(PendingInvoices::class)->settled())->toBe([]);
});

it('reads the list with the same number of queries however long it is', function (): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(PendingInvoices::class)->all();
        app(PendingInvoices::class)->settled();

        return count(DB::getQueryLog());
    };
    markIssued(income('2026-03-10', Studio::client()), '1');
    income('2026-03-10', Contact::factory()->create());
    $few = $count();
    foreach (range(2, 6) as $number) {
        markIssued(income('2026-03-10', Contact::factory()->create()), (string) $number);
        income('2026-03-10', Contact::factory()->create());
    }

    expect($count())->toBe($few);
});

it('works from the panel: the section, the marks and the reminders', function (): void {
    signInAsOwner();
    $client = Studio::client();
    $income = income('2026-03-05', $client, description: 'Canone marzo');
    $own = income('2026-03-14', description: 'Premio');
    $key = "cash_movement-{$income->id}";

    $this->get('/admin/invoices-to-issue')->assertOk()->assertSee('Canone marzo')->assertSee('mancano 2 giorni');
    expect(InvoicesToIssuePage::getNavigationBadge())->toBe('2')->and(InvoicesToIssuePage::getNavigationBadgeColor())->toBe('danger')
        ->and(InvoicesToIssueWidget::canView())->toBeTrue();
    Livewire::test(InvoicesToIssueWidget::class)->assertSee('Pasticceria Bellavista S.r.l.')->assertSee('da emettere entro il 17 marzo: mancano 2 giorni');
    Livewire::test(InvoicingOverviewWidget::class)->assertSee('Entrate da fatturare')->assertSee('la prima entro il 17 marzo');
    Livewire::test(ContactInvoicesTable::class, ['contactId' => $client->id])->assertSee('entrata da fatturare, la prima entro il 17 marzo 2026');
    $this->get('/admin')->assertOk();

    Livewire::test(InvoicesToIssuePage::class)
        ->callTableAction('issued', $key, ['number' => 'abc', 'issued_on' => '2026-03-05'])
        ->assertHasTableActionErrors(['number']);
    Livewire::test(InvoicesToIssuePage::class)
        ->callTableAction('issued', $key, ['number' => '7/2026', 'issued_on' => '2026-03-05'])
        ->assertHasNoTableActionErrors()
        ->callTableAction('notDue', "cash_movement-{$own->id}", ['reason' => 'Premio di un concorso'])
        ->assertHasNoTableActionErrors()
        ->assertSee('Nessuna fattura da emettere');
    expect(InvoicesToIssuePage::getNavigationBadge())->toBeNull()->and(InvoicesToIssueWidget::canView())->toBeFalse();

    Livewire::withQueryParams(['settled' => 1])->test(InvoicesToIssuePage::class)
        ->assertSee('7/2026')->assertSee('Premio di un concorso')
        ->callTableAction('reopen', $key)
        ->assertDontSee('7/2026');
    expect(pendingReferences())->toBe(["cash_movement:{$income->id}"]);
});

it('works from Claude: the deadline on saving, the list, the mark and its correction', function (): void {
    $client = Studio::client();
    $account = Studio::account();

    $saved = claudeReads(SaveIncomeTool::class, ['description' => 'Canone', 'amount' => '200', 'occurred_on' => '2026-03-10', 'account_id' => $account->id, 'contact_id' => $client->id]);
    expect($saved['income'])->not->toHaveKey('invoice')->and($saved['invoice'])->toBe(['status' => 'to_issue', 'deadline' => '2026-03-22', 'days_left' => 7]);
    $id = $saved['income']['id'];

    $list = claudeReads(InvoicesToIssueTool::class)['invoices'];
    expect($list)->toHaveCount(1)->and($list[0])->toMatchArray(['to_do' => 'issue', 'income_id' => $id, 'customer' => 'Pasticceria Bellavista S.r.l.', 'amount' => '200.00 EUR', 'days_left' => 7]);

    claude(MarkIncomeInvoicedTool::class, ['income_ids' => [$id], 'outcome' => 'issued'])->assertHasErrors(['number', 'issued on']);
    claude(MarkIncomeInvoicedTool::class, ['income_ids' => [$id], 'outcome' => 'not_due'])->assertHasErrors(['reason']);
    claude(MarkIncomeInvoicedTool::class, ['income_ids' => [$id + 1], 'outcome' => 'issued', 'number' => '7', 'issued_on' => '2026-03-10'])->assertHasErrors(['non esiste']);

    $marked = claudeReads(MarkIncomeInvoicedTool::class, ['income_ids' => [$id], 'outcome' => 'issued', 'number' => '7/2026', 'issued_on' => '2026-03-10']);
    expect($marked['income'][0]['invoice'])->toBe(['status' => 'issued', 'number' => '7/2026', 'issued_on' => '2026-03-10'])
        ->and($marked['income'][0]['invoice_before']['status'])->toBe('to_issue')
        ->and($marked['still_to_issue_or_send'])->toBe(0)
        ->and(claudeReads(ListIncomeTool::class)['income'][0]['invoice']['number'])->toBe('7/2026');

    $reopened = claudeReads(MarkIncomeInvoicedTool::class, ['income_ids' => [$id], 'outcome' => 'to_issue']);
    expect($reopened['income'][0]['invoice_before']['number'])->toBe('7/2026')->and($reopened['still_to_issue_or_send'])->toBe(1);

    $own = claudeReads(SaveIncomeTool::class, ['income_id' => $id, 'counts_as_revenue' => false]);
    expect($own['invoice'])->toBeNull()->and(claudeReads(InvoicesToIssueTool::class)['invoices'])->toBe([]);
});
