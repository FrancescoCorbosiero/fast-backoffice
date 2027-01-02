<?php

declare(strict_types=1);

namespace App\Modules\Domains\Queries;

use App\Kernel\Money\Money;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Queries\Movements;
use App\Modules\Domains\Data\DomainData;
use Carbon\CarbonImmutable;

/**
 * An expense that may already be this renewal: same amount, tied to no
 * document, and from the same account or naming the domain. Registrars charge
 * up to a month ahead, so it looks that far back from the expiry.
 */
final readonly class RenewalsRecordedByHand
{
    private const int DAYS_AHEAD = 31;

    public function __construct(private Movements $movements) {}

    public function find(DomainData $domain, Money $amount, int $accountId, CarbonImmutable $today): ?MovementData
    {
        $from = $domain->expiresOn->subDays(self::DAYS_AHEAD);

        foreach ($this->movements->between($from, $today, Direction::Out, 1_000) as $movement) {
            if (! $movement->isAllocated() && ! $movement->isPersonal && $movement->amount->equals($amount)
                && ($movement->accountId === $accountId || str_contains(mb_strtolower($movement->description), $domain->name))) {
                return $movement;
            }
        }

        return null;
    }
}
