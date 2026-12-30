<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Queries\Movements;
use App\Modules\Invoicing\Data\IncomeInvoicingData;
use App\Modules\Invoicing\Data\IncomeInvoicingInput;
use App\Modules\Invoicing\Enums\IncomeOutcome;
use App\Modules\Invoicing\Models\IncomeInvoicing;
use App\Modules\Invoicing\Queries\PendingInvoices;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

/**
 * Takes income off the list of invoices to issue: the owner issued the
 * invoice on the Agenzia's portal, or none is due. Marking again corrects
 * the outcome. It issues nothing.
 */
final readonly class MarkIncomeInvoiced
{
    public function __construct(
        private ConnectionInterface $db,
        private Movements $movements,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @param  list<int>  $movementIds  more than one when one invoice covers them all
     * @return list<IncomeInvoicingData>
     *
     * @throws ValidationException
     */
    public function mark(array $movementIds, IncomeInvoicingInput $input): array
    {
        $movementIds = array_values(array_unique($movementIds));

        return $this->db->transaction(function () use ($movementIds, $input): array {
            $income = $this->income($movementIds);
            self::validate($input);
            $this->checkNumber($input, $income);

            return array_map(function (MovementData $movement) use ($input): IncomeInvoicingData {
                $before = IncomeInvoicing::query()->lockForUpdate()->firstWhere('movement_id', $movement->id)?->toData();
                $data = IncomeInvoicing::query()->updateOrCreate(['movement_id' => $movement->id], [
                    'outcome' => $input->outcome,
                    'number' => $input->number,
                    'issued_on' => $input->issuedOn?->toDateString(),
                    'reason' => $input->reason,
                ])->refresh()->toData();

                $this->audit->record('invoicing.income.'.$data->outcome->value, $movement->reference(), [
                    'amount' => $movement->amount->toDecimalString(),
                    ...self::details($data),
                    ...($before === null ? [] : ['before' => self::details($before)]),
                ]);

                return $data;
            }, $income);
        });
    }

    /**
     * @return array<string, string>
     */
    public static function details(IncomeInvoicingData $data): array
    {
        return array_filter([
            'outcome' => $data->outcome->value,
            'number' => $data->number,
            'issued_on' => $data->issuedOn?->toDateString(),
            'reason' => $data->reason,
        ], fn (?string $value): bool => $value !== null);
    }

    /**
     * @param  list<int>  $ids
     * @return list<MovementData>
     */
    private function income(array $ids): array
    {
        $found = $this->movements->byIds($ids);

        if ($ids === [] || count($found) !== count($ids)) {
            throw ValidationException::withMessages(['income' => 'Questa entrata non esiste.']);
        }

        foreach ($found as $movement) {
            if (! PendingInvoices::concerns($movement)) {
                throw ValidationException::withMessages(['income' => "«{$movement->description}» non è un'entrata da fatturare: è un'uscita, non conta nei ricavi o è l'incasso di una fattura del gestionale."]);
            }
        }

        return array_values($found);
    }

    private static function validate(IncomeInvoicingInput $input): void
    {
        $errors = [];

        if ($input->outcome === IncomeOutcome::NotDue && ($input->reason === null || $input->reason === '' || mb_strlen($input->reason) > 200)) {
            $errors['reason'] = 'Serve il motivo, in 200 caratteri al massimo.';
        }
        if ($input->outcome === IncomeOutcome::Issued && preg_match('/^(?=.*\d).{1,20}$/u', $input->number ?? '') !== 1) {
            $errors['number'] = 'Serve il numero della fattura com\'è sul portale: almeno una cifra, 20 caratteri al massimo.';
        }
        if ($input->issuedOn?->greaterThan(Date::today()) === true) {
            $errors['issued_on'] = 'La data della fattura non può essere futura.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * A number typed twice would hide income that has no invoice.
     *
     * @param  list<MovementData>  $income
     */
    private function checkNumber(IncomeInvoicingInput $input, array $income): void
    {
        if ($input->number === null || $input->issuedOn === null) {
            return;
        }

        $customers = array_unique(array_map(fn (MovementData $movement): ?int => $movement->contactId, $income));
        if (count($customers) > 1) {
            throw ValidationException::withMessages(['income' => 'Una fattura ha un solo cliente: queste entrate sono di clienti diversi.']);
        }

        $others = $this->movements->byIds(array_values(IncomeInvoicing::query()
            ->whereRaw('lower(number) = lower(?)', [$input->number])
            ->whereYear('issued_on', $input->issuedOn->year)
            ->whereNotIn('movement_id', array_map(fn (MovementData $movement): int => $movement->id, $income))
            ->get(['movement_id'])->map(fn (IncomeInvoicing $other): int => $other->movement_id)->all()));

        foreach ($others as $other) {
            if ($other->contactId !== $income[0]->contactId) {
                throw ValidationException::withMessages(['number' => "La fattura {$input->number} risulta già emessa a un altro cliente, per «{$other->description}»."]);
            }
            if (! $input->sharesNumber) {
                throw ValidationException::withMessages(['number' => "La fattura {$input->number} è già segnata per «{$other->description}» del {$other->occurredOn->isoFormat('D MMMM YYYY')}. Conferma se copre entrambe le entrate."]);
            }
        }
    }
}
