<?php

declare(strict_types=1);

namespace App\Modules\Domains\Actions;

use App\Kernel\Money\Money;
use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Cash\Actions\RecordMovement;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Data\MovementInput;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Queries\AllocatedMovements;
use App\Modules\Domains\Events\DomainRenewed;
use App\Modules\Domains\Models\Domain;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * "Log renewal" (design.md §5.5): records the payment for the period that
 * ends on the current expiry and moves the expiry forward by the step
 * rule. Idempotent per (domain, expiry): logging twice returns the movement.
 */
final readonly class LogDomainRenewal
{
    public function __construct(
        private ConnectionInterface $db,
        private RecordMovement $movements,
        private AllocatedMovements $allocated,
        private Dispatcher $events,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @param  ?CarbonImmutable  $paidOn  when the money left; the expiry by default
     * @param  ?int  $accountId  the account it left from; the domain's own by default
     * @param  ?Money  $amount  what was really paid, this time only; the usual cost by default
     * @param  ?CarbonImmutable  $expectedExpiry  the expiry the caller means, refused when the domain has another one
     * @param  bool  $automatic  logged by the daily job, nobody confirmed it
     *
     * @throws ValidationException
     */
    public function log(int $domainId, ?CarbonImmutable $paidOn = null, ?int $accountId = null, ?Money $amount = null, ?CarbonImmutable $expectedExpiry = null, bool $automatic = false): MovementData
    {
        return $this->db->transaction(function () use ($domainId, $paidOn, $accountId, $amount, $expectedExpiry, $automatic): MovementData {
            $domain = Domain::query()->lockForUpdate()->findOrFail($domainId);
            $cost = $amount ?? $domain->renewalCost();

            if ($cost === null || ! $cost->isPositive()) {
                throw ValidationException::withMessages(['renewal_cost' => 'Il dominio non ha un costo di rinnovo.']);
            }

            $expiresOn = $domain->expires_on;
            if ($expectedExpiry !== null && ! $expiresOn->equalTo($expectedExpiry)) {
                throw ValidationException::withMessages(['expired_on' => "Il dominio scade il {$expiresOn->toDateString()}, non il {$expectedExpiry->toDateString()}."]);
            }
            $allocation = $domain->allocationFor($expiresOn);
            $existing = $this->allocated->for($allocation);
            if ($existing !== []) {
                if ($expectedExpiry !== null) {
                    throw ValidationException::withMessages(['expired_on' => "Il rinnovo del {$expiresOn->toDateString()} è già registrato: la scadenza del dominio è da correggere."]);
                }

                return $existing[0];
            }

            $accountId ??= $domain->account_id;
            if ($accountId === null) {
                throw ValidationException::withMessages(['account_id' => 'Scegli il conto da cui è uscito il pagamento.']);
            }

            $movement = $this->movements->record(new MovementInput(
                accountId: $accountId,
                direction: Direction::Out,
                amount: $cost,
                occurredOn: $paidOn ?? $expiresOn,
                description: 'Rinnovo dominio '.$domain->name.' ('.$expiresOn->isoFormat('MMM YYYY').')',
                categoryId: $domain->category_id,
                allocation: $allocation,
            ));

            $domain->forceFill(['expires_on' => $domain->expiryAfter($expiresOn)->toDateString()])->save();
            $this->audit->record('domains.domain.renewed', $domain->toData()->reference(), [
                'name' => $domain->name,
                'expired_on' => $expiresOn->toDateString(),
                'expires_on' => $domain->expires_on->toDateString(),
                'amount' => $movement->amount->toDecimalString(),
                'automatic' => $automatic,
            ]);
            $this->events->dispatch(new DomainRenewed($domain->id, $expiresOn, $domain->expires_on, $movement->id));

            return $movement;
        });
    }
}
