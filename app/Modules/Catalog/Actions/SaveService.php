<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Kernel\Reference;
use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Catalog\Data\ServiceData;
use App\Modules\Catalog\Data\ServiceInput;
use App\Modules\Catalog\Models\Service;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * Puts a service in the listino, or corrects one. Documents copy a service's
 * line, so a new price never touches what is already written; a service is
 * never deleted, it is switched off.
 */
final readonly class SaveService
{
    public function __construct(
        private ConnectionInterface $db,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function save(ServiceInput $input, ?int $serviceId = null): ServiceData
    {
        $this->validate($input);

        return $this->db->transaction(function () use ($input, $serviceId): ServiceData {
            $service = $serviceId === null ? new Service(['sort' => self::nextSort()]) : Service::query()->lockForUpdate()->findOrFail($serviceId);
            $priceBefore = $service->exists ? $service->toData()->unitPrice->toDecimalString() : null;

            $service->fill([
                'name' => $input->name,
                'description' => $input->description,
                'unit_price_cents' => $input->unitPrice->cents,
                'currency' => $input->unitPrice->currency,
                'vat_basis_points' => $input->vatRate->basisPoints,
                'natura' => $input->natura,
                'cadence' => $input->cadence,
                'is_active' => $input->isActive,
            ]);
            $changed = array_keys($service->getDirty());
            $service->save();

            $data = $service->toData();
            $reference = Reference::to('service', $data->id);
            $price = $data->unitPrice->toDecimalString();

            if ($priceBefore === null) {
                $this->audit->record('catalog.service.created', $reference, ['name' => $data->name, 'price' => $price]);
            } elseif ($changed !== []) {
                $this->audit->record('catalog.service.updated', $reference, ['name' => $data->name, 'changed' => $changed, 'price_before' => $priceBefore, 'price_after' => $price]);
            }

            return $data;
        });
    }

    private function validate(ServiceInput $input): void
    {
        $errors = [];

        if ($input->name === '' || mb_strlen($input->name) > 120) {
            $errors['name'] = 'Dai al servizio un nome, al massimo di 120 caratteri.';
        }
        if ($input->vatRate->isZero() && $input->natura === null) {
            $errors['natura'] = 'Un servizio senza IVA ha una natura.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Where a new service lands in the listino: after the others.
     */
    private static function nextSort(): int
    {
        $max = Service::query()->max('sort');

        return (is_numeric($max) ? (int) $max : 0) + 1;
    }
}
