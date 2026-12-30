<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Data;

use App\Modules\Invoicing\Enums\IncomeOutcome;
use Carbon\CarbonImmutable;

/**
 * The invoice issued on the portal, with its number and date, or the reason
 * why none is due.
 */
final readonly class IncomeInvoicingInput
{
    private function __construct(
        public IncomeOutcome $outcome,
        public ?string $number,
        public ?CarbonImmutable $issuedOn,
        public ?string $reason,
        public bool $sharesNumber,
    ) {}

    /**
     * @param  bool  $sharesNumber  the same invoice also covers income marked before
     */
    public static function issued(string $number, CarbonImmutable $issuedOn, bool $sharesNumber = false): self
    {
        return new self(IncomeOutcome::Issued, trim($number), $issuedOn->startOfDay(), null, $sharesNumber);
    }

    public static function notDue(string $reason): self
    {
        return new self(IncomeOutcome::NotDue, null, null, trim($reason), false);
    }
}
