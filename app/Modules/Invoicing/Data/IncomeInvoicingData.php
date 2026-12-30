<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Data;

use App\Modules\Invoicing\Enums\IncomeOutcome;
use Carbon\CarbonImmutable;

final readonly class IncomeInvoicingData
{
    public function __construct(
        public int $movementId,
        public IncomeOutcome $outcome,
        public ?string $number,
        public ?CarbonImmutable $issuedOn,
        public ?string $reason,
    ) {}
}
