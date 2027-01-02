<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Data;

use App\Kernel\Money\Money;
use App\Modules\Cash\Data\CategoryTotal;
use App\Modules\Contacts\Data\ContactData;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Invoicing\Data\InvoiceData;
use App\Modules\Journal\Data\EntryData;
use App\Modules\Pipeline\Data\ChangeRequestData;
use App\Modules\Quotes\Data\QuoteData;
use App\Modules\Websites\Data\WebsiteData;
use Carbon\CarbonImmutable;

/**
 * What happened in a period, as far as the back office knows.
 */
final readonly class PeriodReport
{
    /**
     * @param  list<CategoryTotal>  $incomeByCategory
     * @param  list<CategoryTotal>  $expensesByCategory
     * @param  list<InvoiceData>  $documentsIssued  invoices and credit notes
     * @param  list<QuoteData>  $quotesWritten
     * @param  list<QuoteData>  $quotesAccepted
     * @param  list<ContactData>  $newClients
     * @param  list<WebsiteData>  $newWebsites
     * @param  list<DomainData>  $newDomains
     * @param  list<ChangeRequestData>  $changesDeployed
     * @param  list<CategoryTotal>  $personalExpensesByCategory
     * @param  list<EntryData>  $journal  work, calls and decisions; to-dos and monologues stay out
     */
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public Money $income,
        public Money $expenses,
        public array $incomeByCategory,
        public array $expensesByCategory,
        public Money $invoiced,
        public array $documentsIssued,
        public array $quotesWritten,
        public array $quotesAccepted,
        public array $newClients,
        public array $newWebsites,
        public array $newDomains,
        public array $changesDeployed,
        public array $journal,
        public Money $personalIncome,
        public Money $personalExpenses,
        public array $personalExpensesByCategory,
    ) {}
}
