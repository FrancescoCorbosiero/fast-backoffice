<?php

declare(strict_types=1);

use App\Modules\Assistant\Mcp\Tools\LogRecurringExpenseTool;
use App\Modules\Assistant\Mcp\Tools\SaveRecurringExpenseTool;
use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Cash\Actions\LogRecurringExpense;
use App\Modules\Cash\Jobs\LogDueRecurringExpenses;
use App\Modules\Cash\Models\Account;
use App\Modules\Cash\Models\Movement;
use App\Modules\Cash\Models\RecurringExpense;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 06:10'));
    $this->account = Account::factory()->create(['opened_on' => '2027-01-01']);
    $this->expense = fn (array $state = []): RecurringExpense => RecurringExpense::factory()->create(['account_id' => $this->account->id, 'next_due_on' => '2027-01-10', ...$state]);
    $this->run = fn () => app(LogDueRecurringExpenses::class)->run();
});

it('logs what is due today, once, and says so in the audit trail', function (): void {
    $rent = ($this->expense)(['name' => 'Affitto', 'is_personal' => true]);
    ($this->expense)(['name' => 'Domani', 'next_due_on' => '2027-01-11']);

    expect(($this->run)()->succeeded())->toBeTrue();
    $second = ($this->run)();

    $movement = Movement::query()->sole();
    expect($movement->occurred_on->toDateString())->toBe('2027-01-10')->and($movement->is_personal)->toBeTrue()
        ->and($rent->refresh()->next_due_on->toDateString())->toBe('2027-02-10')
        ->and($second->output)->toBe('Nessuna spesa in scadenza.')
        ->and(AuditEntry::query()->where('action', 'cash.recurring_expense.paid')->sole()->details)->toMatchArray(['automatic' => true]);
});

it('catches up every occurrence missed while the scheduler was down', function (): void {
    ($this->expense)();
    $this->travelTo(CarbonImmutable::parse('2027-03-12'));

    ($this->run)();

    expect(Movement::query()->orderBy('occurred_on')->get()->map(fn (Movement $m): string => $m->occurred_on->toDateString())->all())->toBe(['2027-01-10', '2027-02-10', '2027-03-10']);
});

it('leaves alone what is switched off, confirmed by hand or without an account', function (array $state): void {
    ($this->expense)($state);

    expect(($this->run)()->succeeded())->toBeTrue()->and(Movement::query()->count())->toBe(0);
})->with([[['is_active' => false]], [['auto_log' => false]], [['account_id' => null]]]);

it('reports an expense it can\'t log and goes on with the others', function (): void {
    $closed = Account::factory()->create(['is_active' => false]);
    ($this->expense)(['name' => 'Rotta', 'account_id' => $closed->id, 'next_due_on' => '2027-01-09']);
    ($this->expense)(['name' => 'Buona']);

    $result = ($this->run)();

    expect($result->succeeded())->toBeFalse()->and($result->output)->toContain('Rotta: errore', 'Buona')->and(Movement::query()->count())->toBe(1);
});

it('does not count twice an expense already recorded by hand', function (): void {
    $expense = ($this->expense)();
    Movement::factory()->for($this->account)->out(5_000, '2027-01-10')->create();

    $result = ($this->run)();

    expect($result->succeeded())->toBeFalse()->and($result->output)->toContain('da controllare')
        ->and(Movement::query()->count())->toBe(1)->and($expense->refresh()->next_due_on->toDateString())->toBe('2027-01-10');
});

it('does not log back what the owner reopened, until it is skipped', function (): void {
    $expense = ($this->expense)();
    $january = ['recurring_expense_id' => $expense->id, 'due_on' => '2027-01-10'];
    ($this->run)();

    expect(claudeReads(LogRecurringExpenseTool::class, $january + ['action' => 'undo']))->toMatchArray(['next_due_on' => '2027-01-10', 'logs_itself_on_next_due' => false]);
    ($this->run)();
    expect(Movement::query()->count())->toBe(0);

    expect(claudeReads(LogRecurringExpenseTool::class, $january + ['action' => 'skip']))->toMatchArray(['next_due_on' => '2027-02-10', 'logs_itself_on_next_due' => true]);
    claude(LogRecurringExpenseTool::class, $january + ['action' => 'skip'])->assertHasErrors(['2027-02-10']);
    $this->travelTo(CarbonImmutable::parse('2027-02-10 06:10'));
    ($this->run)();
    expect(Movement::query()->sole()->occurred_on->toDateString())->toBe('2027-02-10');
});

it('reopens a skipped occurrence', function (): void {
    $expense = ($this->expense)();
    $january = ['recurring_expense_id' => $expense->id, 'due_on' => '2027-01-10'];
    claude(LogRecurringExpenseTool::class, $january + ['action' => 'skip'])->assertOk();
    claude(SaveRecurringExpenseTool::class, ['recurring_expense_id' => $expense->id, 'frequency' => 'yearly'])->assertHasErrors(['pagata o saltata']);

    claude(LogRecurringExpenseTool::class, $january + ['action' => 'undo'])->assertOk();

    expect($expense->refresh()->next_due_on->toDateString())->toBe('2027-01-10');
});

it('corrects a payment that came to something else, and nothing around it', function (): void {
    $expense = ($this->expense)(['name' => 'Utenze', 'is_personal' => true]);
    ($this->run)();
    $january = ['recurring_expense_id' => $expense->id, 'due_on' => '2027-01-10', 'action' => 'correct'];

    $corrected = claudeReads(LogRecurringExpenseTool::class, $january + ['amount' => '92.40']);

    $movement = Movement::query()->sole();
    expect($corrected['expense']['amount'])->toBe('92.40 EUR')->and($corrected['next_due_on'])->toBe('2027-02-10')
        ->and($movement->is_personal)->toBeTrue()->and($movement->allocation)->toBe("recurring_expense:{$expense->id}:2027-01-10")
        ->and($expense->refresh()->amount_cents)->toBe(5000);
    claude(LogRecurringExpenseTool::class, $january)->assertHasErrors(['che cosa correggere']);
    claude(LogRecurringExpenseTool::class, [...$january, 'due_on' => '2027-02-10', 'amount' => '1'])->assertHasErrors(['non ha un pagamento']);
    claude(LogRecurringExpenseTool::class, $january + ['amount' => '0'])->assertHasErrors(['maggiore di zero']);
    claude(LogRecurringExpenseTool::class, $january + ['paid_on' => '2027-01-11'])->assertHasErrors(['data futura']);
});

it('refuses to log an occurrence that somebody has just closed', function (): void {
    $expense = ($this->expense)();
    $log = app(LogRecurringExpense::class);
    $log->log($expense->id);

    expect(fn () => $log->log($expense->id, expectedDueOn: CarbonImmutable::parse('2027-01-10')))->toThrow(ValidationException::class)
        ->and(Movement::query()->count())->toBe(1);
});

it('lets one expense wait for a confirmation', function (): void {
    $expense = ($this->expense)();
    $saved = claudeReads(SaveRecurringExpenseTool::class, ['recurring_expense_id' => $expense->id, 'auto_log' => false]);

    expect($saved['recurring_expense'])->toMatchArray(['auto_log' => false, 'logs_itself_on_next_due' => false])
        ->and($saved['changes'])->toBe([['field' => 'auto_log', 'before' => 'sì', 'after' => 'no']]);
});
