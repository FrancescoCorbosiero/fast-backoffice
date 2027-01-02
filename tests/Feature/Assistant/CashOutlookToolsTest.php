<?php

declare(strict_types=1);

use App\Modules\Assistant\Mcp\Tools\CashFlowProjectionTool;
use App\Modules\Assistant\Mcp\Tools\ListRecurringExpensesTool;
use App\Modules\Assistant\Mcp\Tools\LogRecurringExpenseTool;
use App\Modules\Assistant\Mcp\Tools\SaveExpenseTool;
use App\Modules\Assistant\Mcp\Tools\SaveRecurringExpenseTool;
use App\Modules\Assistant\Mcp\Tools\WebsitesStatusTool;
use App\Modules\Cash\Models\Account;
use App\Modules\Cash\Models\Category;
use App\Modules\Cash\Models\Movement;
use App\Modules\Cash\Models\RecurringExpense;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Websites\Models\Website;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-05-20 10:00'));
});

it('puts a cost on a schedule, corrects it and switches it off', function (): void {
    $account = Account::factory()->create();
    $category = Category::factory()->create(['kind' => 'expense', 'name' => 'Server']);
    $created = claudeReads(SaveRecurringExpenseTool::class, ['name' => 'VPS', 'amount' => '12,50', 'frequency' => 'monthly', 'first_due_on' => '2026-06-05', 'account_id' => $account->id, 'category_id' => $category->id]);
    $id = $created['recurring_expense']['id'];
    expect($created['created'])->toBeTrue()
        ->and($created['recurring_expense'])->toMatchArray(['amount' => '12.50 EUR', 'next_due_on' => '2026-06-05', 'category' => 'Server', 'is_overdue' => false])
        ->and($created['recurring_expense']['url'])->toEndWith("/admin/cash/recurring-expenses/{$id}/edit")
        ->and(Movement::query()->count())->toBe(0);
    claude(SaveRecurringExpenseTool::class, ['name' => 'Dominio', 'amount' => '10', 'frequency' => 'yearly', 'first_due_on' => '2026-07-01'])->assertOk();
    expect(claudeReads(ListRecurringExpensesTool::class)['business_total_per_year'])->toBe('160.00 EUR');

    $edited = claudeReads(SaveRecurringExpenseTool::class, ['recurring_expense_id' => $id, 'amount' => '15', 'first_due_on' => '2026-06-10', 'category_id' => 0]);
    expect(array_column($edited['changes'], 'field'))->toBe(['amount', 'first_due_on', 'category_id'])
        ->and($edited['recurring_expense']['next_due_on'])->toBe('2026-06-10')
        ->and(RecurringExpense::query()->findOrFail($id)->account_id)->toBe($account->id);

    claude(SaveRecurringExpenseTool::class, ['recurring_expense_id' => $id, 'is_active' => false])->assertOk();
    expect(claudeReads(ListRecurringExpensesTool::class)['recurring_expenses'])->toHaveCount(1)
        ->and(claudeReads(ListRecurringExpensesTool::class, ['include_inactive' => true])['recurring_expenses'])->toHaveCount(2);
});

it('refuses a schedule that would be wrong', function (array $arguments, string $message): void {
    RecurringExpense::factory()->create(['name' => 'Figma']);

    claude(SaveRecurringExpenseTool::class, $arguments + ['name' => 'VPS', 'amount' => '10', 'frequency' => 'monthly', 'first_due_on' => '2026-06-05'])->assertHasErrors([$message]);
    expect(RecurringExpense::query()->count())->toBe(1);
})->with([
    'same name' => [['name' => ' figma '], 'già una spesa ricorrente attiva'],
    'ambiguous amount' => [['amount' => '1.500'], 'non è un numero leggibile'],
    'zero' => [['amount' => '0'], 'maggiore di zero'],
    'unknown account' => [['account_id' => 999], 'conto attivo'],
    'unknown category' => [['category_id' => 999], 'categoria di spesa'],
    'unknown contact' => [['contact_id' => 999], 'contatto non esiste'],
    'unknown id' => [['recurring_expense_id' => 999], 'spesa ricorrente non esiste'],
]);

it('logs the occurrence it is told, once, and takes it back', function (): void {
    $account = Account::factory()->create(['opening_balance_cents' => 10_000]);
    $expense = RecurringExpense::factory()->create(['account_id' => $account->id, 'next_due_on' => '2026-04-20']);
    $april = ['recurring_expense_id' => $expense->id, 'due_on' => '2026-04-20', 'action' => 'pay'];
    expect(claudeReads(ListRecurringExpensesTool::class)['recurring_expenses'][0]['is_overdue'])->toBeTrue();

    $paid = claudeReads(LogRecurringExpenseTool::class, $april + ['paid_on' => '2026-04-22', 'amount' => '55']);
    expect($paid['expense'])->toMatchArray(['amount' => '55.00 EUR', 'occurred_on' => '2026-04-22'])
        ->and($paid['account_balance'])->toBe('45.00 EUR')->and($paid['next_due_on'])->toBe('2026-05-20');

    // The same call again doesn't pay May.
    claude(LogRecurringExpenseTool::class, $april)->assertHasErrors(['2026-05-20']);
    expect(Movement::query()->count())->toBe(1);

    $undone = claudeReads(LogRecurringExpenseTool::class, ['action' => 'undo'] + $april);
    expect($undone['next_due_on'])->toBe('2026-04-20')->and(Movement::query()->count())->toBe(0);
    claude(LogRecurringExpenseTool::class, ['action' => 'undo'] + $april)->assertHasErrors(['non ha pagamenti']);
});

it('does not count twice an expense already recorded by hand, nor pay ahead of time', function (): void {
    $account = Account::factory()->create();
    $expense = RecurringExpense::factory()->create(['account_id' => $account->id, 'next_due_on' => '2026-05-10']);
    claude(SaveExpenseTool::class, ['description' => 'Figma', 'amount' => '50', 'occurred_on' => '2026-05-10', 'account_id' => $account->id])->assertOk();
    $may = ['recurring_expense_id' => $expense->id, 'due_on' => '2026-05-10', 'action' => 'pay'];

    claude(LogRecurringExpenseTool::class, $may)->assertHasErrors(['confirm_repeated']);
    claude(LogRecurringExpenseTool::class, $may + ['confirm_repeated' => true])->assertOk();
    claude(LogRecurringExpenseTool::class, ['recurring_expense_id' => $expense->id, 'due_on' => '2026-06-10', 'action' => 'pay'])->assertHasErrors(['data futura']);
    claude(SaveRecurringExpenseTool::class, ['recurring_expense_id' => $expense->id, 'is_active' => false])->assertOk();
    claude(LogRecurringExpenseTool::class, ['recurring_expense_id' => $expense->id, 'due_on' => '2026-06-10', 'action' => 'pay', 'paid_on' => '2026-05-19'])->assertHasErrors(['disattivata']);

    expect(Movement::query()->count())->toBe(2);
});

it('reads the coming months, with what is overdue in the first', function (): void {
    RecurringExpense::factory()->create(['next_due_on' => '2026-04-20']);

    $projection = claudeReads(CashFlowProjectionTool::class, ['months' => 2]);

    expect($projection['months'])->toBe([
        ['month' => '2026-05', 'in' => '0.00 EUR', 'out' => '100.00 EUR', 'net' => '-100.00 EUR'],
        ['month' => '2026-06', 'in' => '0.00 EUR', 'out' => '50.00 EUR', 'net' => '-50.00 EUR'],
    ])->and($projection['expected_out'])->toBe('150.00 EUR')
        ->and(array_column($projection['items'], 'is_overdue'))->toBe([true, false, false])
        ->and(claudeReads(CashFlowProjectionTool::class)['months'])->toHaveCount(6);
    claude(CashFlowProjectionTool::class, ['months' => 25])->assertHasErrors();
});

it('says which websites are down, the worst first', function (): void {
    $contact = Contact::factory()->create();
    $site = fn (string $name, array $state) => Website::factory()->create(['contact_id' => $contact->id, 'name' => $name, 'url' => "https://{$name}.test", 'host' => "{$name}.test", 'uptime_enabled' => true, 'last_checked_at' => now(), ...$state]);
    $site('bene', ['is_up' => true, 'last_status_code' => 200]);
    $site('spento', ['uptime_enabled' => false, 'is_up' => false, 'down_since' => now()]);
    $site('nuovo', ['last_checked_at' => null, 'is_up' => null]);
    $site('incerto', ['is_up' => false, 'consecutive_failures' => 1]);
    $site('rotto', ['is_up' => false, 'down_since' => now()->subHour()]);

    $status = claudeReads(WebsitesStatusTool::class);

    expect($status['down'])->toBe(1)
        ->and(array_column($status['websites'], 'state', 'name'))->toBe(['rotto' => 'down', 'incerto' => 'failing', 'nuovo' => 'not_checked', 'spento' => 'not_checked', 'bene' => 'up'])
        ->and($status['websites'][0]['down_since'])->toBe('2026-05-20 09:00')
        ->and($status['websites'][3]['down_since'])->toBeNull();
});
