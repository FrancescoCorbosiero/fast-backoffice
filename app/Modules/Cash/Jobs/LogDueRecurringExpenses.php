<?php

declare(strict_types=1);

namespace App\Modules\Cash\Jobs;

use App\Modules\Cash\Actions\LogRecurringExpense;
use App\Modules\Cash\Data\RecurringExpenseData;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Queries\Movements;
use App\Modules\Cash\Queries\RecurringExpenses;
use App\Modules\Scheduling\Contracts\ScheduledJob;
use App\Modules\Scheduling\Data\JobResult;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Every day: each recurring expense that logs itself gets the payment of
 * every occurrence that has come, at the expected amount, on its due date.
 * What can't be logged stays due, where the owner sees it.
 */
final readonly class LogDueRecurringExpenses implements ScheduledJob
{
    public function __construct(
        private RecurringExpenses $expenses,
        private Movements $movements,
        private LogRecurringExpense $log,
    ) {}

    public function key(): string
    {
        return 'cash.log-recurring';
    }

    public function label(): string
    {
        return 'Spese ricorrenti';
    }

    public function description(): string
    {
        return 'Registra in cassa le spese ricorrenti arrivate alla scadenza.';
    }

    public function defaultCron(): string
    {
        return '10 6 * * *';
    }

    public function run(): JobResult
    {
        $today = Date::today();
        $lines = [];
        $failures = 0;

        foreach ($this->expenses->due($today) as $expense) {
            try {
                while ($expense !== null && $expense->logsItself() && $expense->nextDueOn->lessThanOrEqualTo($today)) {
                    $recorded = $this->recordedByHand($expense);
                    if ($recorded !== null) {
                        $failures++;
                        $lines[] = "{$expense->name}: da controllare, c'è già una spesa uguale il {$recorded}";

                        break;
                    }

                    $movement = $this->log->log($expense->id, expectedDueOn: $expense->nextDueOn, automatic: true);
                    $lines[] = "{$movement->description}: {$movement->amount->toDecimalString()}";
                    $expense = $this->expenses->find($expense->id);
                }
            } catch (Throwable $exception) {
                $failures++;
                $lines[] = "{$expense->name}: errore, {$exception->getMessage()}";
            }
        }

        $output = $lines === [] ? 'Nessuna spesa in scadenza.' : implode("\n", $lines);

        return $failures === 0 ? JobResult::success($output) : JobResult::failure($output);
    }

    /**
     * The day of an expense that looks like this one and belongs to no
     * document: logging the occurrence too would count it twice.
     */
    private function recordedByHand(RecurringExpenseData $expense): ?string
    {
        foreach ($this->movements->between($expense->nextDueOn, $expense->nextDueOn, Direction::Out) as $movement) {
            if (! $movement->isAllocated() && $movement->accountId === $expense->accountId && $movement->amount->equals($expense->amount)) {
                return $movement->occurredOn->format('d/m/Y');
            }
        }

        return null;
    }
}
