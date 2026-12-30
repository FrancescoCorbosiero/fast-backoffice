<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Data;

use App\Kernel\Money\Money;
use App\Kernel\Reference;
use Carbon\CarbonImmutable;

/**
 * An invoice that still has to reach SdI: income with no invoice yet, or a
 * document issued in the app and not sent.
 */
final readonly class PendingInvoice
{
    /**
     * @param  Reference  $reference  the cash movement, or the issued document
     * @param  ?Reference  $paymentRequest  the request the income paid, which the app can turn into an invoice
     */
    public function __construct(
        public Reference $reference,
        public CarbonImmutable $operationOn,
        public Money $amount,
        public string $description,
        public ?int $contactId,
        public ?string $customerName,
        public ?Reference $paymentRequest = null,
    ) {}

    /**
     * Issued in the app: only the sending is missing.
     */
    public function isIssued(): bool
    {
        return $this->reference->is('invoice');
    }

    public function deadline(): CarbonImmutable
    {
        return SdiDeadline::for($this->operationOn);
    }

    public function daysLeft(CarbonImmutable $today): int
    {
        return SdiDeadline::daysLeft($this->operationOn, $today);
    }

    public function countdown(CarbonImmutable $today): string
    {
        $days = $this->daysLeft($today);

        return match (true) {
            $days < -1 => 'in ritardo di '.abs($days).' giorni',
            $days === -1 => 'in ritardo di un giorno',
            $days === 0 => 'scade oggi',
            $days === 1 => 'manca un giorno',
            default => "mancano {$days} giorni",
        };
    }

    public function color(CarbonImmutable $today): string
    {
        return $this->daysLeft($today) < 3 ? 'danger' : 'warning';
    }
}
