<?php

declare(strict_types=1);

namespace App\Modules\Domains\Actions;

use App\Kernel\Money\Money;
use App\Modules\Cash\Actions\UpdateMovement;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Data\MovementInput;
use App\Modules\Cash\Queries\AllocatedMovements;
use App\Modules\Domains\Models\Domain;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * What a renewal already logged really cost, when and from which account.
 * The expiry and the usual cost don't change.
 */
final readonly class CorrectDomainRenewal
{
    public function __construct(
        private AllocatedMovements $allocated,
        private UpdateMovement $update,
    ) {}

    /**
     * @param  CarbonImmutable  $expiredOn  the expiry the renewal was for
     *
     * @throws ValidationException
     */
    public function correct(int $domainId, CarbonImmutable $expiredOn, ?Money $amount = null, ?CarbonImmutable $paidOn = null, ?int $accountId = null): MovementData
    {
        $allocation = Domain::query()->findOrFail($domainId)->allocationFor($expiredOn);
        $payment = $this->allocated->for($allocation)[0]
            ?? throw ValidationException::withMessages(['expired_on' => "La scadenza del {$expiredOn->toDateString()} non ha un rinnovo registrato."]);

        return $this->update->update($payment->id, new MovementInput(
            accountId: $accountId ?? $payment->accountId,
            direction: $payment->direction,
            amount: $amount ?? $payment->amount,
            occurredOn: $paidOn ?? $payment->occurredOn,
            description: $payment->description,
            categoryId: $payment->categoryId,
            contactId: $payment->contactId,
            allocation: $allocation,
            isTaxable: $payment->isTaxable,
            notes: $payment->notes,
            isPersonal: $payment->isPersonal,
        ), $allocation);
    }
}
