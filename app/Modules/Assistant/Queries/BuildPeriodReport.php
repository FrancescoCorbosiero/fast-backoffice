<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Queries;

use App\Kernel\Money\Money;
use App\Modules\Assistant\Data\PeriodReport;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Queries\Analytics;
use App\Modules\Contacts\Queries\SearchContacts;
use App\Modules\Domains\Queries\Domains;
use App\Modules\Invoicing\Data\InvoiceData;
use App\Modules\Invoicing\Enums\DocumentType;
use App\Modules\Invoicing\Queries\Invoices;
use App\Modules\Journal\Queries\Journal;
use App\Modules\Pipeline\Queries\ChangeRequests;
use App\Modules\Quotes\Queries\Quotes;
use App\Modules\Websites\Queries\Websites;
use Carbon\CarbonImmutable;

/**
 * Income and expenses follow the dashboard's rule: transfers and the owner's
 * own money don't count; the owner's has its own totals. Invoiced is net of the credit notes.
 */
final readonly class BuildPeriodReport
{
    public function __construct(
        private Analytics $analytics,
        private Invoices $invoices,
        private Quotes $quotes,
        private SearchContacts $contacts,
        private Websites $websites,
        private Domains $domains,
        private ChangeRequests $changeRequests,
        private Journal $journal,
    ) {}

    public function month(CarbonImmutable $month): PeriodReport
    {
        $from = $month->startOfMonth();
        $to = $month->endOfMonth();
        $documents = $this->invoices->issuedBetween($from, $to);

        return new PeriodReport(
            from: $from,
            to: $to,
            income: $this->analytics->total(Direction::In, $from, $to),
            expenses: $this->analytics->total(Direction::Out, $from, $to),
            incomeByCategory: $this->analytics->byCategory(Direction::In, $from, $to),
            expensesByCategory: $this->analytics->byCategory(Direction::Out, $from, $to),
            invoiced: self::total($documents, DocumentType::Invoice)->minus(self::total($documents, DocumentType::CreditNote)),
            documentsIssued: $documents,
            quotesWritten: $this->quotes->issuedBetween($from, $to),
            quotesAccepted: $this->quotes->acceptedBetween($from, $to),
            newClients: $this->contacts->clientsCreatedBetween($from, $to),
            newWebsites: $this->websites->createdBetween($from, $to),
            newDomains: $this->domains->createdBetween($from, $to),
            changesDeployed: $this->changeRequests->deployedBetween($from, $to),
            journal: $this->journal->doneBetween($from, $to),
            personalIncome: $this->analytics->personalTotal(Direction::In, $from, $to),
            personalExpenses: $this->analytics->personalTotal(Direction::Out, $from, $to),
            personalExpensesByCategory: $this->analytics->personalByCategory(Direction::Out, $from, $to),
        );
    }

    /**
     * @param  list<InvoiceData>  $documents
     */
    private static function total(array $documents, DocumentType $type): Money
    {
        return Money::sum(array_map(fn (InvoiceData $document): Money => $document->total, array_values(array_filter($documents, fn (InvoiceData $document): bool => $document->type === $type))));
    }
}
