<?php

declare(strict_types=1);

namespace App\Modules\Domains\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Domains\Data\DomainInput;
use App\Modules\Domains\Models\Domain;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

final readonly class UpdateDomain
{
    public function __construct(
        private ConnectionInterface $db,
        private CreateDomain $create,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function update(int $domainId, DomainInput $input): DomainData
    {
        $this->create->validate($input, $domainId);

        return $this->db->transaction(function () use ($domainId, $input): DomainData {
            $domain = Domain::query()->lockForUpdate()->findOrFail($domainId);
            $expiredOn = $domain->expires_on->toDateString();
            $domain->fill(CreateDomain::attributes($input));
            $changed = array_keys($domain->getDirty());
            $domain->save();
            $data = $domain->toData();

            if ($changed !== []) {
                $this->audit->record('domains.domain.updated', $data->reference(), [
                    'name' => $data->name,
                    'changed' => $changed,
                    'expires_on_before' => $expiredOn,
                    'expires_on_after' => $data->expiresOn->toDateString(),
                ]);
            }

            return $data;
        });
    }
}
