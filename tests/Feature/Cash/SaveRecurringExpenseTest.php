<?php

declare(strict_types=1);

use App\Kernel\Money\Money;
use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Cash\Actions\LogRecurringExpense;
use App\Modules\Cash\Actions\UndoRecurringExpensePayment;
use App\Modules\Cash\Filament\Resources\RecurringExpenses\Pages\CreateRecurringExpense;
use App\Modules\Cash\Filament\Resources\RecurringExpenses\Pages\EditRecurringExpense;
use App\Modules\Cash\Models\Account;
use App\Modules\Cash\Models\Category;
use App\Modules\Cash\Models\Movement;
use App\Modules\Cash\Models\RecurringExpense;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(fn () => signInAsOwner());

it('moves the next due date with the first date while nothing is paid', function (): void {
    $expense = RecurringExpense::factory()->create(['next_due_on' => '2026-01-20']);

    Livewire::test(EditRecurringExpense::class, ['record' => $expense->id])
        ->fillForm(['started_on' => '2026-02-05'])->call('save')->assertHasNoFormErrors();

    expect($expense->refresh()->next_due_on->toDateString())->toBe('2026-02-05');
});

it('creates an expense from the panel, due on its first date, and records it', function (): void {
    Livewire::test(CreateRecurringExpense::class)
        ->fillForm(['name' => 'VPS', 'amount' => '12,50', 'frequency' => 'monthly', 'started_on' => '2026-03-31'])->call('create')->assertHasNoFormErrors();

    $expense = RecurringExpense::query()->sole();
    expect($expense->amount_cents)->toBe(1250)->and($expense->next_due_on->toDateString())->toBe('2026-03-31')
        ->and(AuditEntry::query()->where('action', 'cash.recurring_expense.created')->sole()->subject)->toBe("recurring_expense:{$expense->id}");
});

it('fixes the schedule once an occurrence is paid, but not the amount', function (): void {
    $expense = RecurringExpense::factory()->create(['account_id' => Account::factory()->create()->id]);
    app(LogRecurringExpense::class)->log($expense->id);

    Livewire::test(EditRecurringExpense::class, ['record' => $expense->id])
        ->fillForm(['started_on' => '2026-02-05', 'frequency' => 'yearly'])->call('save')->assertHasFormErrors(['started_on', 'frequency']);
    Livewire::test(EditRecurringExpense::class, ['record' => $expense->id])
        ->fillForm(['amount' => '60'])->call('save')->assertHasNoFormErrors();

    expect($expense->refresh()->amount_cents)->toBe(6000)->and($expense->next_due_on->toDateString())->toBe('2026-02-20')->and($expense->started_on->toDateString())->toBe('2026-01-20');
});

it('refuses an income category and a zero amount', function (): void {
    $income = Category::factory()->create(['kind' => 'income']);
    $expense = RecurringExpense::factory()->create();

    Livewire::test(EditRecurringExpense::class, ['record' => $expense->id])
        ->fillForm(['amount' => '0', 'category_id' => $income->id])->call('save')->assertHasFormErrors(['category_id']);
    expect($expense->refresh()->amount_cents)->toBe(5000);
});

it('takes back the latest payment only, and the occurrence is due again', function (): void {
    $account = Account::factory()->create();
    $expense = RecurringExpense::factory()->create(['account_id' => $account->id, 'next_due_on' => '2026-01-31']);
    $other = RecurringExpense::factory()->create(['id' => $expense->id * 10 + 1, 'account_id' => $account->id]);
    $log = app(LogRecurringExpense::class);
    $log->log($other->id);
    // January is paid after February: the latest is still February's.
    $log->log($expense->id, CarbonImmutable::parse('2026-03-10'));
    $log->log($expense->id, CarbonImmutable::parse('2026-02-28'), amount: new Money(6_100));
    $undo = app(UndoRecurringExpensePayment::class);

    expect(fn () => $undo->undo($expense->id, CarbonImmutable::parse('2026-01-31')))->toThrow(ValidationException::class, '2026-02-28')
        ->and(Movement::query()->max('amount_cents'))->toBe(6100);

    expect($undo->undo($expense->id, CarbonImmutable::parse('2026-02-28'))->nextDueOn->toDateString())->toBe('2026-02-28')
        ->and($undo->undo($expense->id, CarbonImmutable::parse('2026-01-31'))->nextDueOn->toDateString())->toBe('2026-01-31')
        ->and(Movement::query()->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'cash.movement.deleted')->count())->toBe(2)
        ->and(fn () => $undo->undo($expense->id, CarbonImmutable::parse('2026-01-31')))->toThrow(ValidationException::class, 'non ha pagamenti');
});
