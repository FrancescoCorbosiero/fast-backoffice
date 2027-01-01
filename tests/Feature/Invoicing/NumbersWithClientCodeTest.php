<?php

declare(strict_types=1);

use App\Modules\Assistant\Mcp\Tools\InvoicesToIssueTool;
use App\Modules\Cash\Models\Movement;
use App\Modules\Invoicing\Actions\CreateCreditNote;
use App\Modules\Invoicing\Actions\IssueInvoice;
use App\Modules\Invoicing\Actions\MarkIncomeInvoiced;
use App\Modules\Invoicing\Data\IncomeInvoicingInput;
use App\Modules\Invoicing\Filament\Pages\InvoicesToIssuePage;
use App\Modules\Settings\Actions\SaveNumberingSeries;
use App\Modules\Settings\Data\NumberingSeries;
use App\Modules\Settings\Queries\GetNumberingSeries;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Invoicing\Studio;

beforeEach(function (): void {
    Studio::configure();
    app(SaveNumberingSeries::class)->save(NumberingSeries::default());
    $this->travelTo('2027-01-15');
    $this->first = Studio::client(['code' => 'ABC']);
    $this->second = Studio::client(['code' => 'XYZ', 'vat_number' => '01234567897']);
});

it('counts once for every client and says whose the invoice is, in the XML too', function (): void {
    $one = Studio::issued($this->first, [Studio::line('Canone', '150')], '2027-01-10');
    $two = Studio::issued($this->second, [Studio::line('Canone', '150')], '2027-01-11');
    $note = app(IssueInvoice::class)->issue(app(CreateCreditNote::class)->create($one->id)->id, CarbonImmutable::parse('2027-01-12'));

    expect([$one->numberText, $two->numberText, $note->numberText])->toBe(['2027/001-ABC', '2027/002-XYZ', '2027/003-ABC']);

    $xml = collect(Storage::disk('files-local')->allFiles())->filter(fn (string $file): bool => str_ends_with($file, '.xml'))
        ->map(fn (string $file): string => (string) Storage::disk('files-local')->get($file))->implode('');
    expect($xml)->toContain('<Numero>2027/001-ABC</Numero>');
});

it('keeps the number of an issued invoice when the code changes', function (): void {
    $invoice = Studio::issued($this->first, [Studio::line('Canone', '150')], '2027-01-10');
    $this->first->update(['code' => 'NEW']);

    expect($invoice->numberText)->toBe('2027/001-ABC')
        ->and(Studio::issued($this->first, [Studio::line('Canone', '150')], '2027-01-10')->numberText)->toBe('2027/002-NEW');
});

it('refuses to issue without a code, and takes no number', function (): void {
    $this->first->update(['code' => null]);

    expect(fn () => Studio::issued($this->first, [Studio::line('Canone', '150')], '2027-01-10'))->toThrow(ValidationException::class, 'codice cliente')
        ->and(Studio::issued($this->second, [Studio::line('Canone', '150')], '2027-01-10')->numberText)->toBe('2027/001-XYZ');
});

it('goes on after the numbers used on the portal, this year only', function (?string $before): void {
    if ($before !== null) {
        Studio::issued($this->first, [Studio::line('Canone', '150')], $before);
    }
    $old = Movement::factory()->in(10_000, '2026-12-20')->create(['contact_id' => $this->first->id]);
    $new = Movement::factory()->in(10_000, '2027-01-08')->create(['contact_id' => $this->second->id]);
    app(MarkIncomeInvoiced::class)->mark([$old->id], IncomeInvoicingInput::issued('2026/041', CarbonImmutable::parse('2026-12-28')));
    app(MarkIncomeInvoiced::class)->mark([$new->id], IncomeInvoicingInput::issued('2027/004-XYZ', CarbonImmutable::parse('2027-01-09')));

    expect(Studio::issued($this->first, [Studio::line('Canone', '150')], '2027-01-10')->numberText)->toBe('2027/005-ABC');
})->with(['nothing issued here yet' => null, 'one issued here' => '2027-01-02']);

it('suggests the numbers to type on the portal, in order, skipping income without a client', function (): void {
    $a = Movement::factory()->in(15_000, '2027-01-05')->create(['contact_id' => $this->second->id]);
    Movement::factory()->in(15_000, '2027-01-06')->create(['contact_id' => null]);
    Movement::factory()->in(15_000, '2027-01-07')->create(['contact_id' => $this->first->id]);

    expect(array_column(claudeReads(InvoicesToIssueTool::class)['invoices'], 'suggested_number'))->toBe(['2027/001-XYZ', null, '2027/002-ABC']);

    $this->actingAs(App\Models\User::factory()->create());
    Livewire::test(InvoicesToIssuePage::class)
        ->assertSee('2027/001-XYZ')
        ->mountTableAction('issued', 'cash_movement-'.$a->id)
        ->assertTableActionDataSet(['number' => '2027/001-XYZ']);
});

it('moves the series already saved to the new format, keeping the opening numbers', function (): void {
    Studio::configure();
    $migration = require app_path('Modules/Settings/Database/Migrations/2027_01_01_000200_put_the_client_code_in_invoice_numbers.php');
    $migration->up();

    expect(app(GetNumberingSeries::class)->get()->get('invoices')->render(7, 2027, 'ABC'))->toBe('2027/007-ABC');
});
