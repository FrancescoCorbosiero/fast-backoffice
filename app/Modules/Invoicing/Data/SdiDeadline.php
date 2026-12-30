<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Data;

use Carbon\CarbonImmutable;

/**
 * The last day an invoice can reach SdI: 12 days from the operation, which
 * for a service is its payment (sdi.md §3). A Saturday or a holiday does not
 * move it (Agenzia delle Entrate, risposta 129/2020).
 */
final readonly class SdiDeadline
{
    private const int DAYS = 12;

    public static function for(CarbonImmutable $operationOn): CarbonImmutable
    {
        return $operationOn->startOfDay()->addDays(self::DAYS);
    }

    /**
     * Negative when late.
     */
    public static function daysLeft(CarbonImmutable $operationOn, CarbonImmutable $today): int
    {
        return (int) $today->startOfDay()->diffInDays(self::for($operationOn), absolute: false);
    }
}
