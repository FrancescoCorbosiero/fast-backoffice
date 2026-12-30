<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Queries;

use App\Kernel\Money\Money;
use App\Modules\Assistant\Data\LateCustomer;
use App\Modules\Assistant\Data\LateDocument;
use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Invoicing\Data\InvoiceData;
use App\Modules\Invoicing\Enums\PaymentState;
use App\Modules\Invoicing\Queries\Invoices;
use App\Modules\Invoicing\Queries\PaymentRequests;
use Carbon\CarbonImmutable;

/**
 * Who owes money past its due date. Nobody is ever marked late: it follows
 * from the due dates and the payments recorded.
 */
final readonly class LateCustomers
{
    public function __construct(
        private Invoices $invoices,
        private PaymentRequests $paymentRequests,
        private FindContact $contacts,
    ) {}

    /**
     * @return list<LateCustomer> the largest amount first
     */
    public function on(CarbonImmutable $today): array
    {
        $today = $today->startOfDay();
        $byContact = [];
        foreach ([...$this->lateInvoices($today), ...$this->lateRequests($today)] as $document) {
            $byContact[$document->contactId][] = $document;
        }

        $contacts = [];
        foreach ($this->contacts->byIds(array_keys($byContact)) as $contact) {
            $contacts[$contact->id] = $contact;
        }

        $late = [];
        foreach ($byContact as $contactId => $documents) {
            usort($documents, fn (LateDocument $a, LateDocument $b): int => $a->dueOn <=> $b->dueOn);
            $contact = $contacts[$contactId] ?? null;
            $late[] = new LateCustomer(
                contactId: $contactId,
                name: $contact->displayName ?? $documents[0]->customerName,
                email: $contact?->email,
                phone: $contact?->phone,
                outstanding: Money::sum(array_map(fn (LateDocument $document): Money => $document->outstanding, $documents)),
                documents: $documents,
            );
        }
        usort($late, fn (LateCustomer $a, LateCustomer $b): int => $b->outstanding->cents <=> $a->outstanding->cents);

        return $late;
    }

    /**
     * @return list<LateDocument>
     */
    private function lateInvoices(CarbonImmutable $today): array
    {
        $overdue = array_filter($this->invoices->receivables(), fn (InvoiceData $invoice): bool => $invoice->paymentState($today) === PaymentState::Overdue);
        $credited = $this->invoices->creditedAmounts(array_values(array_map(fn (InvoiceData $invoice): int => $invoice->id, $overdue)));

        $late = [];
        foreach ($overdue as $invoice) {
            $outstanding = isset($credited[$invoice->id]) ? $invoice->outstanding()->minus($credited[$invoice->id]) : $invoice->outstanding();

            if ($invoice->dueOn !== null && $outstanding->isPositive()) {
                $late[] = new LateDocument($invoice->reference(), $invoice->title(), $invoice->contactId, $invoice->customerName, $invoice->dueOn, self::days($invoice->dueOn, $today), $outstanding);
            }
        }

        return $late;
    }

    /**
     * @return list<LateDocument>
     */
    private function lateRequests(CarbonImmutable $today): array
    {
        $late = [];
        foreach ($this->paymentRequests->open() as $request) {
            $outstanding = $request->total->minus($request->paid);

            if ($request->dueOn !== null && $request->dueOn->lessThan($today) && $outstanding->isPositive()) {
                $late[] = new LateDocument($request->reference(), $request->title(), $request->contactId, $request->customerName, $request->dueOn, self::days($request->dueOn, $today), $outstanding);
            }
        }

        return $late;
    }

    private static function days(CarbonImmutable $dueOn, CarbonImmutable $today): int
    {
        return (int) round($dueOn->startOfDay()->diffInDays($today, absolute: true));
    }
}
