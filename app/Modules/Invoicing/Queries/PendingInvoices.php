<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Queries;

use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Queries\Movements;
use App\Modules\Contacts\Data\ContactData;
use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Invoicing\Data\IncomeInvoicingData;
use App\Modules\Invoicing\Data\InvoiceData;
use App\Modules\Invoicing\Data\PendingInvoice;
use App\Modules\Invoicing\Models\IncomeInvoicing;
use LogicException;

/**
 * The invoices still to issue or to send. Nothing is stored for them: income
 * counts until an invoice, or an outcome marked by the owner, takes it off.
 */
final readonly class PendingInvoices
{
    /** Paying one of these is income, but the document is not an invoice. */
    private const string PAYMENT_REQUEST = 'payment_request';

    public function __construct(
        private Movements $movements,
        private Invoices $invoices,
        private FindContact $contacts,
    ) {}

    /**
     * Income to invoice and issued documents to send.
     *
     * @return list<PendingInvoice> the most urgent first
     */
    public function all(): array
    {
        $pending = [
            ...$this->income(),
            ...array_map(fn (InvoiceData $invoice): PendingInvoice => new PendingInvoice(
                reference: $invoice->reference(),
                operationOn: $invoice->issuedOn ?? throw new LogicException("Invoice {$invoice->id} is issued without a date."),
                amount: $invoice->total,
                description: $invoice->title(),
                contactId: $invoice->contactId,
                customerName: $invoice->customerName,
            ), $this->invoices->toSend()),
        ];
        usort($pending, fn (PendingInvoice $a, PendingInvoice $b): int => $a->operationOn <=> $b->operationOn);

        return $pending;
    }

    /**
     * Income that no invoice covers.
     *
     * @return list<PendingInvoice> the most urgent first
     */
    public function income(?int $contactId = null): array
    {
        $movements = $this->movements->revenueWithoutDocument([self::PAYMENT_REQUEST], $this->settledIds(), $contactId);
        $names = $this->names($movements);

        return array_map(fn (MovementData $movement): PendingInvoice => new PendingInvoice(
            reference: $movement->reference(),
            operationOn: $movement->occurredOn,
            amount: $movement->amount,
            description: $movement->description,
            contactId: $movement->contactId,
            customerName: $names[$movement->contactId ?? 0] ?? null,
            paymentRequest: $movement->allocation,
        ), $movements);
    }

    /**
     * Whether an invoice is due for this movement, unless its outcome says
     * otherwise: money that counts as revenue and pays no invoice of the app.
     */
    public static function concerns(MovementData $movement): bool
    {
        return $movement->direction === Direction::In
            && $movement->isTaxable
            && ($movement->allocation === null || $movement->allocation->is(self::PAYMENT_REQUEST));
    }

    /**
     * @param  list<int>  $movementIds
     * @return array<int, IncomeInvoicingData> by movement id, only those with an outcome
     */
    public function outcomes(array $movementIds): array
    {
        $outcomes = [];
        foreach (IncomeInvoicing::query()->whereIn('movement_id', $movementIds)->get() as $outcome) {
            $outcomes[$outcome->movement_id] = $outcome->toData();
        }

        return $outcomes;
    }

    /**
     * The latest outcomes, to check them or take one back.
     *
     * @return list<array{income: MovementData, outcome: IncomeInvoicingData, customerName: ?string}> the last marked first
     */
    public function settled(int $limit = 100): array
    {
        $outcomes = IncomeInvoicing::query()->orderByDesc('updated_at')->orderByDesc('id')->limit($limit)->get();
        $movements = $this->movements->byIds(array_values($outcomes->map(fn (IncomeInvoicing $outcome): int => $outcome->movement_id)->all()));
        $names = $this->names(array_values($movements));
        $settled = [];

        foreach ($outcomes as $outcome) {
            $movement = $movements[$outcome->movement_id];
            $settled[] = ['income' => $movement, 'outcome' => $outcome->toData(), 'customerName' => $names[$movement->contactId ?? 0] ?? null];
        }

        return $settled;
    }

    /**
     * @return list<int>
     */
    private function settledIds(): array
    {
        return array_values(IncomeInvoicing::query()->get(['movement_id'])->map(fn (IncomeInvoicing $outcome): int => $outcome->movement_id)->all());
    }

    /**
     * @param  list<MovementData>  $movements
     * @return array<int, string> by contact id
     */
    private function names(array $movements): array
    {
        $ids = [];
        foreach ($movements as $movement) {
            if ($movement->contactId !== null) {
                $ids[$movement->contactId] = $movement->contactId;
            }
        }

        return array_map(fn (ContactData $contact): string => $contact->displayName, $this->contacts->byIds(array_values($ids)));
    }
}
