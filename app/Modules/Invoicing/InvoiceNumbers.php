<?php

declare(strict_types=1);

namespace App\Modules\Invoicing;

use App\Kernel\Numbering\NumberSequence;
use App\Modules\Invoicing\Actions\ImportFatturaPa;
use App\Modules\Invoicing\Enums\IncomeOutcome;
use App\Modules\Invoicing\Models\IncomeInvoicing;
use App\Modules\Settings\Data\Series;

/**
 * The progressive of an invoice: after the last one issued here and the
 * last one the owner issued on the Agenzia's portal and noted here.
 */
final readonly class InvoiceNumbers
{
    /** Beyond this it's a typo or another tool's code, not the year's progressive. */
    private const int LARGEST = 99_999;

    public function __construct(
        private NumberSequence $sequence,
        private DocumentContext $context,
    ) {}

    /**
     * Takes the next number. Must run inside the issuing transaction.
     */
    public function allocate(Series $series, int $year): int
    {
        $portal = $this->lastOnPortal($series, $year);

        if ($this->sequence->last($series->code, $year) !== null) {
            $this->sequence->advanceTo($series->code, $year, $portal);
        }

        return $this->sequence->next($series->code, $year, max($series->openingNumberFor($year), $portal + 1));
    }

    /**
     * The number allocate() would give now, without taking it.
     */
    public function peek(Series $series, int $year): int
    {
        $last = $this->sequence->last($series->code, $year) ?? $series->openingNumberFor($year) - 1;

        return max($last, $this->lastOnPortal($series, $year)) + 1;
    }

    private function lastOnPortal(Series $series, int $year): int
    {
        if ($series->code !== $this->context->defaults()->invoiceSeries) {
            return 0;
        }

        $last = 0;
        foreach (IncomeInvoicing::query()->where('outcome', IncomeOutcome::Issued)->whereYear('issued_on', $year)->get(['number']) as $noted) {
            $number = ImportFatturaPa::numberFrom($noted->number ?? '0');
            $last = $number <= self::LARGEST ? max($last, $number) : $last;
        }

        return $last;
    }
}
