<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Queries\BuildPeriodReport;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Data\CategoryTotal;
use App\Modules\Contacts\Data\ContactData;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Invoicing\Data\InvoiceData;
use App\Modules\Journal\Data\EntryData;
use App\Modules\Pipeline\Data\ChangeRequestData;
use App\Modules\Quotes\Data\QuoteData;
use App\Modules\Websites\Data\WebsiteData;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class MonthlyReportTool extends Tool
{
    protected string $name = 'monthly_report';

    protected string $title = 'Report del mese';

    protected string $description = 'Che cosa è stato fatto in un mese: incassi e spese, fatture emesse, preventivi, nuovi clienti, siti e domini, modifiche ai siti messe online, lavori, telefonate e decisioni annotati nel diario. cash è la sola attività; personal è il denaro personale del titolare; overall è quanto è entrato e uscito in tutto, senza giroconti e prestiti. Conta solo ciò che è registrato nel gestionale.';

    public function __construct(private readonly BuildPeriodReport $report) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'month' => $schema->string()->description('YYYY-MM. Il mese in corso se assente.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate(['month' => ['nullable', 'date_format:Y-m']], Rules::MESSAGES);
        $today = Date::today();
        $month = Shape::nullableString($input, 'month');
        $report = $this->report->month($month === null ? $today : CarbonImmutable::parse($month.'-01'));

        return Response::structured([
            'from' => $report->from->toDateString(),
            'to' => $report->to->toDateString(),
            'month_still_open' => $report->to->greaterThanOrEqualTo($today),
            'cash' => [
                'income' => Present::money($report->income),
                'expenses' => Present::money($report->expenses),
                'result' => Present::money($report->income->minus($report->expenses)),
                'income_by_category' => array_map(fn (CategoryTotal $category): array => Present::category($category), $report->incomeByCategory),
                'expenses_by_category' => array_map(fn (CategoryTotal $category): array => Present::category($category), $report->expensesByCategory),
            ],
            'personal' => [
                'income' => Present::money($report->personalIncome),
                'expenses' => Present::money($report->personalExpenses),
                'expenses_by_category' => array_map(fn (CategoryTotal $category): array => Present::category($category), $report->personalExpensesByCategory),
            ],
            'overall' => [
                'income' => Present::money($report->income->plus($report->personalIncome)),
                'expenses' => Present::money($report->expenses->plus($report->personalExpenses)),
                'result' => Present::money($report->income->plus($report->personalIncome)->minus($report->expenses)->minus($report->personalExpenses)),
            ],
            'invoiced_net_of_credit_notes' => Present::money($report->invoiced),
            'documents_issued' => array_map(fn (InvoiceData $invoice): array => Present::invoice($invoice, $today), $report->documentsIssued),
            'quotes_written' => array_map(fn (QuoteData $quote): array => Present::quote($quote, $today), $report->quotesWritten),
            'quotes_accepted' => array_map(fn (QuoteData $quote): array => Present::quote($quote, $today), $report->quotesAccepted),
            'new_clients' => array_map(fn (ContactData $contact): array => ['name' => $contact->displayName, 'url' => Present::link($contact->reference())], $report->newClients),
            'new_websites' => array_map(fn (WebsiteData $website): array => ['name' => $website->name, 'host' => $website->host, 'url' => Present::link($website->reference())], $report->newWebsites),
            'new_domains' => array_map(fn (DomainData $domain): array => ['name' => $domain->name, 'url' => Present::link($domain->reference())], $report->newDomains),
            'changes_online' => array_map(fn (ChangeRequestData $change): array => ['client' => $change->clientName, 'website' => $change->websiteName, 'request' => mb_strimwidth($change->requestText, 0, 200, '…'), 'url' => Present::link($change->reference())], $report->changesDeployed),
            'journal' => array_map(fn (EntryData $entry): array => Present::journalEntry($entry), $report->journal),
        ]);
    }
}
