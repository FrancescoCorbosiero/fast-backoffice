<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Data;

use App\Kernel\Money\Money;
use App\Kernel\Reference;
use Carbon\CarbonImmutable;

/**
 * An invoice or a payment request past its due date.
 */
final readonly class LateDocument
{
    public function __construct(
        public Reference $reference,
        public string $title,
        public int $contactId,
        public string $customerName,
        public CarbonImmutable $dueOn,
        public int $daysLate,
        public Money $outstanding,
    ) {}
}
