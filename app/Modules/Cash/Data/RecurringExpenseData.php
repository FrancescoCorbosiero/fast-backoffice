<?php

declare(strict_types=1);

namespace App\Modules\Cash\Data;

use App\Kernel\Dates\Frequency;
use App\Kernel\Money\Money;
use App\Kernel\Reference;
use Carbon\CarbonImmutable;

final readonly class RecurringExpenseData
{
    public function __construct(
        public int $id,
        public string $name,
        public Money $amount,
        public Frequency $frequency,
        public CarbonImmutable $startedOn,
        public CarbonImmutable $nextDueOn,
        public ?int $accountId,
        public ?int $categoryId,
        public ?int $contactId,
        public bool $isActive,
        public ?string $notes = null,
        public bool $isPersonal = false,
        public bool $autoLog = true,
        public ?CarbonImmutable $heldDueOn = null,
    ) {}

    public function reference(): Reference
    {
        return Reference::to('recurring_expense', $this->id);
    }

    /**
     * Whether the daily job logs the occurrence that is due. Not the one the
     * owner reopened, until it is paid or skipped, and not without an account.
     */
    public function logsItself(): bool
    {
        return $this->isActive && $this->autoLog && $this->accountId !== null && $this->heldDueOn?->equalTo($this->nextDueOn) !== true;
    }

    public function isOverdue(CarbonImmutable $today): bool
    {
        return $this->isActive && $this->nextDueOn->lessThan($today->startOfDay());
    }
}
