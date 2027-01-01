<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Queries;

use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Invoicing\Data\PendingInvoice;
use App\Modules\Invoicing\DocumentContext;
use App\Modules\Invoicing\InvoiceNumbers;
use Carbon\CarbonImmutable;

/**
 * The number to type on the Agenzia's portal for each invoice still to
 * issue, in the order given. A suggestion: it takes no number, and it only
 * knows the invoices recorded here.
 */
final readonly class SuggestedNumbers
{
    public function __construct(
        private InvoiceNumbers $numbers,
        private DocumentContext $context,
        private FindContact $contacts,
    ) {}

    /**
     * @param  list<PendingInvoice>  $pending
     * @return array<string, string> by reference; without the ones whose customer or code is missing
     */
    public function for(array $pending, CarbonImmutable $today): array
    {
        $toIssue = array_filter($pending, fn (PendingInvoice $invoice): bool => ! $invoice->isIssued());

        if ($toIssue === []) {
            return [];
        }

        $contacts = $this->contacts->byIds(array_values(array_filter(array_map(fn (PendingInvoice $invoice): ?int => $invoice->contactId, $toIssue))));
        $series = $this->context->series()->get($this->context->defaults()->invoiceSeries);
        $next = $this->numbers->peek($series, $today->year);
        $suggested = [];

        foreach ($toIssue as $invoice) {
            $contact = $contacts[$invoice->contactId ?? 0] ?? null;

            if ($contact !== null && ($contact->code !== null || ! $series->needsClient())) {
                $suggested[$invoice->reference->toString()] = $series->render($next++, $today->year, $contact->code);
            }
        }

        return $suggested;
    }
}
