<?php

declare(strict_types=1);

namespace App\Modules\Domains\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Cash\Actions\DeleteMovement;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Queries\AllocatedMovements;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Domains\Models\Domain;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * The latest renewal didn't happen: its payment goes and the expiry comes
 * back. The domain evidently didn't renew by itself, so auto-renew goes off,
 * which also keeps the daily job from logging it back.
 */
final readonly class UndoDomainRenewal
{
    public function __construct(
        private ConnectionInterface $db,
        private AllocatedMovements $allocated,
        private DeleteMovement $deleteMovement,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @param  CarbonImmutable  $expiredOn  the expiry the renewal was for
     *
     * @throws ValidationException
     */
    public function undo(int $domainId, CarbonImmutable $expiredOn): DomainData
    {
        return $this->db->transaction(function () use ($domainId, $expiredOn): DomainData {
            $domain = Domain::query()->lockForUpdate()->findOrFail($domainId);
            $allocation = $domain->allocationFor($expiredOn);
            $renewals = $this->allocated->matching('domain_renewal', $domainId.':');
            // The key ends with an ISO date, so the latest renewal sorts last.
            $keys = array_map(fn (MovementData $movement): string => (string) $movement->allocation?->toString(), $renewals);

            if ($keys === [] || max($keys) !== $allocation->toString()) {
                throw ValidationException::withMessages(['expired_on' => $keys === []
                    ? 'Questo dominio non ha rinnovi registrati.'
                    : 'Si annulla solo l\'ultimo rinnovo, quello della scadenza del '.substr(max($keys), -10).'.']);
            }

            foreach ($this->allocated->for($allocation) as $movement) {
                $this->deleteMovement->delete($movement->id, $allocation);
            }
            $domain->forceFill(['expires_on' => $expiredOn->toDateString(), 'auto_renew' => false])->save();
            $data = $domain->toData();
            $this->audit->record('domains.domain.renewal_undone', $data->reference(), ['name' => $data->name, 'expires_on' => $expiredOn->toDateString()]);

            return $data;
        });
    }
}
