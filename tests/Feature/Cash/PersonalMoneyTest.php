<?php

declare(strict_types=1);

use App\Modules\Assistant\Mcp\Tools\CashFlowProjectionTool;
use App\Modules\Assistant\Mcp\Tools\InvoicesToIssueTool;
use App\Modules\Assistant\Mcp\Tools\ListAccountsTool;
use App\Modules\Assistant\Mcp\Tools\ListRecurringExpensesTool;
use App\Modules\Assistant\Mcp\Tools\LogRecurringExpenseTool;
use App\Modules\Assistant\Mcp\Tools\MonthlyReportTool;
use App\Modules\Assistant\Mcp\Tools\SaveExpenseTool;
use App\Modules\Assistant\Mcp\Tools\SaveIncomeTool;
use App\Modules\Assistant\Mcp\Tools\SaveRecurringExpenseTool;
use App\Modules\Cash\Filament\Resources\Movements\Pages\CreateMovement;
use App\Modules\Cash\Filament\Resources\Movements\Pages\EditMovement;
use App\Modules\Cash\Models\Account;
use App\Modules\Cash\Models\Category;
use App\Modules\Cash\Models\Movement;
use App\Modules\Cash\Models\RecurringExpense;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-05-20 10:00'));
    $this->account = Account::factory()->create(['opening_balance_cents' => 100_000]);
});

it('keeps personal money in the balance and out of the business, with its own totals', function (): void {
    $on = ['occurred_on' => '2026-05-10', 'account_id' => $this->account->id];
    claude(SaveExpenseTool::class, ['description' => 'Server', 'amount' => '50', ...$on])->assertOk();
    claude(SaveExpenseTool::class, ['description' => 'Bollo', 'amount' => '200', 'is_personal' => true, 'new_category' => 'Auto', ...$on])->assertOk();
    claude(SaveIncomeTool::class, ['description' => 'Regalo', 'amount' => '30', 'is_personal' => true, ...$on])->assertOk();
    // A loan is neither the business's revenue nor personal income.
    claude(SaveIncomeTool::class, ['description' => 'Prestito', 'amount' => '500', 'counts_as_revenue' => false, ...$on])->assertOk();

    $report = claudeReads(MonthlyReportTool::class);
    expect($report['cash'])->toMatchArray(['income' => '0.00 EUR', 'expenses' => '50.00 EUR'])
        ->and($report['personal'])->toBe(['income' => '30.00 EUR', 'expenses' => '200.00 EUR', 'expenses_by_category' => [['name' => 'Auto', 'total' => '200.00 EUR', 'movements' => 1]]])
        ->and($report['overall'])->toBe(['income' => '30.00 EUR', 'expenses' => '250.00 EUR', 'result' => '-220.00 EUR'])
        ->and(claudeReads(ListAccountsTool::class)['accounts'][0]['balance'])->toBe('1280.00 EUR')
        ->and(claudeReads(InvoicesToIssueTool::class)['invoices'])->toBe([]);
});

it('moves an expense between the two and back', function (): void {
    $id = claudeReads(SaveExpenseTool::class, ['description' => 'Telefono', 'amount' => '20', 'occurred_on' => '2026-05-10', 'account_id' => $this->account->id])['expense']['id'];

    $personal = claudeReads(SaveExpenseTool::class, ['expense_id' => $id, 'is_personal' => true]);
    expect($personal['changes'])->toContain(['field' => 'is_personal', 'before' => 'no', 'after' => 'sì'])
        ->and(claudeReads(SaveExpenseTool::class, ['expense_id' => $id, 'amount' => '21'])['expense']['is_personal'])->toBeTrue()
        ->and(claudeReads(MonthlyReportTool::class)['cash']['expenses'])->toBe('0.00 EUR');

    claude(SaveExpenseTool::class, ['expense_id' => $id, 'is_personal' => false])->assertOk();
    expect(claudeReads(MonthlyReportTool::class)['cash']['expenses'])->toBe('21.00 EUR');
});

it('asks for an invoice again when income turns out to be revenue', function (): void {
    $income = ['description' => 'Bonifico', 'amount' => '20', 'occurred_on' => '2026-05-10', 'account_id' => $this->account->id];
    claude(SaveIncomeTool::class, $income + ['is_personal' => true, 'counts_as_revenue' => true])->assertHasErrors(['solo uno dei due']);
    $id = claudeReads(SaveIncomeTool::class, $income + ['is_personal' => true])['income']['id'];

    claude(SaveIncomeTool::class, ['income_id' => $id, 'counts_as_revenue' => true])->assertOk();

    expect(Movement::query()->sole()->is_personal)->toBeFalse()->and(claudeReads(InvoicesToIssueTool::class)['invoices'])->toHaveCount(1);
});

it('passes a personal recurring expense on to its payments and the projection', function (): void {
    RecurringExpense::factory()->create(['next_due_on' => '2026-05-25', 'amount_cents' => 1_000]);
    $saved = claudeReads(SaveRecurringExpenseTool::class, ['name' => 'Assicurazione auto', 'amount' => '400', 'frequency' => 'yearly', 'first_due_on' => '2026-05-15', 'account_id' => $this->account->id, 'is_personal' => true, 'new_category' => 'Auto']);
    $id = $saved['recurring_expense']['id'];

    expect($saved['recurring_expense'])->toMatchArray(['is_personal' => true, 'category' => 'Auto'])
        ->and(claudeReads(ListRecurringExpensesTool::class))->toMatchArray(['business_total_per_year' => '120.00 EUR', 'personal_total_per_year' => '400.00 EUR'])
        ->and(claudeReads(CashFlowProjectionTool::class, ['months' => 1]))->toMatchArray(['expected_out' => '410.00 EUR', 'expected_out_personal' => '400.00 EUR']);

    claude(LogRecurringExpenseTool::class, ['recurring_expense_id' => $id, 'due_on' => '2026-05-15', 'action' => 'pay'])->assertOk();
    $movement = Movement::query()->sole();
    expect($movement->is_personal)->toBeTrue()->and($movement->is_taxable)->toBeFalse();
});

it('creates no category when the recurring expense is refused', function (): void {
    claude(SaveRecurringExpenseTool::class, ['name' => 'Auto', 'amount' => '0', 'frequency' => 'yearly', 'first_due_on' => '2026-06-15', 'new_category' => 'Auto'])->assertHasErrors(['maggiore di zero']);

    expect(Category::query()->where('name', 'Auto')->exists())->toBeFalse();
});

it('marks a movement as personal from the panel, and keeps it so', function (): void {
    signInAsOwner();
    Livewire::test(CreateMovement::class)
        ->fillForm(['direction' => 'out', 'amount' => '80', 'occurred_on' => '2026-05-10', 'account_id' => $this->account->id, 'description' => 'Palestra', 'is_personal' => true])
        ->call('create')->assertHasNoFormErrors();
    $movement = Movement::query()->sole();
    Livewire::test(EditMovement::class, ['record' => $movement->id])->fillForm(['amount' => '90'])->call('save')->assertHasNoFormErrors();
    expect($movement->refresh()->is_personal)->toBeTrue()->and($movement->is_taxable)->toBeFalse()->and($movement->amount_cents)->toBe(9000);

    Livewire::test(EditMovement::class, ['record' => $movement->id])->fillForm(['is_personal' => false, 'is_taxable' => true])->call('save')->assertHasNoFormErrors();
    expect($movement->refresh()->is_taxable)->toBeTrue();
});
