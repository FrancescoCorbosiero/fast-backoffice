<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Support;

use App\Kernel\Money\Money;
use App\Kernel\Reference;
use App\Modules\Audit\Data\AuditEntryData;
use App\Modules\Cash\Data\AccountData;
use App\Modules\Cash\Data\CategoryTotal;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Data\RecurringExpenseData;
use App\Modules\Catalog\Data\ServiceData;
use App\Modules\Contacts\Data\ContactData;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Invoicing\Data\IncomeInvoicingData;
use App\Modules\Invoicing\Data\InvoiceData;
use App\Modules\Invoicing\Data\RecurringInvoiceData;
use App\Modules\Invoicing\Data\SdiDeadline;
use App\Modules\Invoicing\Enums\DocumentType;
use App\Modules\Invoicing\Enums\IncomeOutcome;
use App\Modules\Invoicing\Enums\InvoiceStatus;
use App\Modules\Invoicing\Queries\PendingInvoices;
use App\Modules\Journal\Data\EntryData;
use App\Modules\Leads\Data\LeadData;
use App\Modules\Quotes\Data\QuoteData;
use App\Modules\Quotes\Enums\QuoteStatus;
use App\Modules\Repositories\Data\RepositoryData;
use App\Modules\Websites\Data\WebsiteData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;

/**
 * The records as Claude reads them: amounts as decimal strings, dates as
 * YYYY-MM-DD, and the panel page where the owner can check.
 */
final readonly class Present
{
    private const array PATHS = [
        'contact' => 'contacts/{id}',
        'website' => 'websites/{id}',
        'domain' => 'domains/{id}',
        'repository' => 'repositories', // one page too
        'invoice' => 'invoices/{id}',
        'recurring_invoice' => 'recurring-invoices/{id}/edit',
        'supplier_invoice' => 'supplier-invoices/{id}',
        'quote' => 'quotes/{id}',
        'payment_request' => 'payment-requests/{id}',
        'change_request' => 'change-requests/{id}',
        'cash_account' => 'cash/accounts/{id}/edit',
        'cash_movement' => 'cash/movements/{id}/edit',
        'recurring_expense' => 'cash/recurring-expenses/{id}/edit',
        'service' => 'catalog', // the services share one page
        'journal_entry' => 'journal', // one page too
        'lead' => 'leads/{id}',
        'booking' => 'bookings/{id}',
    ];

    public static function money(Money $amount): string
    {
        return $amount->toDecimalString().' '.$amount->currency;
    }

    public static function link(Reference $reference): ?string
    {
        $path = self::PATHS[$reference->type] ?? null;

        // With the pipeline off (docs/pipeline.md §2) a request has no page.
        if ($reference->type === 'change_request' && ! Route::has('filament.admin.resources.change-requests.view')) {
            return null;
        }

        return $path === null ? null : url('/admin/'.str_replace('{id}', $reference->key, $path));
    }

    /**
     * @return array<string, mixed>
     */
    public static function contact(ContactData $contact): array
    {
        return [
            'id' => $contact->id,
            'name' => $contact->displayName,
            'code' => $contact->code,
            'kind' => $contact->kind->value,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'vat_number' => $contact->vatNumber?->number,
            'city' => $contact->address->city,
            'url' => self::link($contact->reference()),
        ];
    }

    /**
     * @return list<string> what an invoice will need and the contact doesn't have yet
     */
    public static function missingForInvoicing(ContactData $contact): array
    {
        return array_values(array_filter([
            $contact->vatNumber === null && $contact->taxCode === null ? 'partita IVA o codice fiscale' : null,
            $contact->address->isComplete() ? null : 'indirizzo completo (via, CAP, comune, provincia)',
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    public static function account(AccountData $account): array
    {
        return [
            'id' => $account->id,
            'name' => $account->name,
            'type' => $account->type->value,
            'iban' => $account->iban,
            'opening_balance' => self::money($account->openingBalance),
            'opened_on' => $account->openedOn->toDateString(),
            'is_active' => $account->isActive,
            'balance' => self::money($account->balance),
            'url' => self::link(Reference::to('cash_account', $account->id)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function service(ServiceData $service): array
    {
        return [
            'id' => $service->id,
            'name' => $service->name,
            'description' => $service->description,
            'unit_price' => self::money($service->unitPrice),
            'vat_percent' => $service->vatRate->toPercentString(),
            'cadence' => $service->cadence?->value,
            'is_active' => $service->isActive,
            'url' => self::link(Reference::to('service', $service->id)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function movement(MovementData $movement, ?string $account, ?string $category): array
    {
        return [
            'id' => $movement->id,
            'description' => $movement->description,
            'amount' => self::money($movement->amount),
            'occurred_on' => $movement->occurredOn->toDateString(),
            'account' => $account,
            'category' => $category,
            'contact_id' => $movement->contactId,
            'notes' => $movement->notes,
            'counts_as_revenue' => $movement->isTaxable,
            'is_personal' => $movement->isPersonal,
            'can_be_corrected_here' => ! $movement->isAllocated(),
            'url' => self::link($movement->reference()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function recurringExpense(RecurringExpenseData $expense, ?string $account, ?string $category, CarbonImmutable $today): array
    {
        return [
            'id' => $expense->id,
            'name' => $expense->name,
            'amount' => self::money($expense->amount),
            'frequency' => $expense->frequency->value,
            'next_due_on' => $expense->isActive ? $expense->nextDueOn->toDateString() : null,
            'is_overdue' => $expense->isOverdue($today),
            'account_id' => $expense->accountId,
            'account' => $account,
            'category' => $category,
            'contact_id' => $expense->contactId,
            'is_active' => $expense->isActive,
            'is_personal' => $expense->isPersonal,
            'auto_log' => $expense->autoLog,
            'logs_itself_on_next_due' => $expense->logsItself(),
            'notes' => $expense->notes,
            'url' => self::link($expense->reference()),
        ];
    }

    /**
     * Whether an income has its invoice; null when none is due for it, or
     * when it pays an invoice of the back office.
     *
     * @return ?array<string, mixed>
     */
    public static function incomeInvoice(MovementData $movement, ?IncomeInvoicingData $outcome, CarbonImmutable $today): ?array
    {
        return match (true) {
            ! PendingInvoices::concerns($movement) => null,
            $outcome === null => [
                'status' => 'to_issue',
                'deadline' => SdiDeadline::for($movement->occurredOn)->toDateString(),
                'days_left' => SdiDeadline::daysLeft($movement->occurredOn, $today),
            ],
            $outcome->outcome === IncomeOutcome::Issued => ['status' => 'issued', 'number' => $outcome->number, 'issued_on' => $outcome->issuedOn?->toDateString()],
            default => ['status' => 'not_due', 'reason' => $outcome->reason],
        };
    }

    /**
     * @return array<string, mixed>
     */
    public static function website(WebsiteData $website): array
    {
        return [
            'id' => $website->id,
            'contact_id' => $website->contactId,
            'name' => $website->name,
            'address' => $website->url,
            'status' => $website->status->label(),
            'hosting_provider' => $website->hostingProvider,
            'hosting_renews_on' => $website->hostingRenewsOn?->toDateString(),
            'hosting_frequency' => $website->hostingFrequency?->value,
            'hosting_cost' => $website->hostingCost === null ? null : self::money($website->hostingCost),
            'has_subscription' => $website->subscriptionId !== null,
            'is_up' => $website->isUp,
            'notes' => $website->notes,
            'url' => self::link($website->reference()),
        ];
    }

    /**
     * A website's recurring invoice.
     *
     * @return array<string, mixed>
     */
    public static function subscription(RecurringInvoiceData $schedule): array
    {
        return [
            'is_active' => $schedule->isActive,
            'net_per_invoice' => self::money($schedule->net()),
            'frequency' => $schedule->frequency->value,
            'next_invoice_on' => $schedule->isActive ? $schedule->nextIssueOn->toDateString() : null,
            'last_invoice_on' => $schedule->lastIssuedOn?->toDateString(),
            'payment_terms_days' => $schedule->paymentTermsDays,
            'issues_by_itself' => $schedule->autoIssue,
            'lines' => Lines::present($schedule->lines),
            'url' => self::link($schedule->reference()),
        ];
    }

    /**
     * @param  bool  $whole  the text in full: a list would grow past what one answer can carry
     * @return array<string, mixed>
     */
    public static function journalEntry(EntryData $entry, bool $whole = false): array
    {
        $length = mb_strlen($entry->text);
        $isCut = ! $whole && $length > 300;

        return [
            'id' => $entry->id,
            'kind' => $entry->kind->value,
            'occurred_on' => $entry->occurredOn->toDateString(),
            'text' => $isCut ? mb_substr($entry->text, 0, 300).'…' : $entry->text,
            'text_is_cut' => $isCut,
            'characters' => $length,
            'contact_id' => $entry->contactId,
            'website_id' => $entry->websiteId,
            'url' => self::link($entry->reference()),
        ];
    }

    /**
     * @param  bool  $whole  the notes in full, as for a journal entry
     * @return array<string, mixed>
     */
    public static function lead(LeadData $lead, CarbonImmutable $today, bool $whole = false): array
    {
        $isCut = ! $whole && mb_strlen((string) $lead->notes) > 300;

        return [
            'id' => $lead->id,
            'name' => $lead->name,
            'company' => $lead->company,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'source' => $lead->source,
            'status' => $lead->status->value,
            'estimated_value' => $lead->estimatedValue === null ? null : self::money($lead->estimatedValue),
            'next_follow_up_on' => $lead->nextFollowUpOn?->toDateString(),
            'follow_up_is_due' => $lead->isFollowUpDue($today),
            // The latest is at the end: that is what a cut list keeps.
            'notes' => $isCut ? '…'.mb_substr((string) $lead->notes, -300) : $lead->notes,
            'notes_are_cut' => $isCut,
            'lost_reason' => $lead->lostReason,
            'contact_id' => $lead->contactId,
            'url' => self::link($lead->reference()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function auditEntry(AuditEntryData $entry): array
    {
        return [
            'at' => $entry->createdAt->format('Y-m-d H:i'),
            'by' => match (true) {
                $entry->channel !== null => 'titolare, con '.$entry->channel->label(),
                $entry->actorId !== null => 'titolare, dal pannello',
                default => 'sistema',
            },
            'action' => $entry->action,
            'subject' => $entry->subject,
            'details' => $entry->details,
            'url' => $entry->subject === null ? null : self::link(Reference::fromString($entry->subject)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function domain(DomainData $domain): array
    {
        return [
            'id' => $domain->id,
            'contact_id' => $domain->contactId,
            'website_id' => $domain->websiteId,
            'name' => $domain->name,
            'registrar' => $domain->registrar,
            'expires_on' => $domain->expiresOn->toDateString(),
            'auto_renew' => $domain->autoRenew,
            'renewal_months' => $domain->renewalMonths,
            'renewal_cost' => $domain->renewalCost === null ? null : self::money($domain->renewalCost),
            'account_id' => $domain->accountId,
            'renewal_logs_itself' => $domain->logsItsRenewal(),
            'notes' => $domain->notes,
            'url' => self::link($domain->reference()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function repository(RepositoryData $repository): array
    {
        return [
            'id' => $repository->id,
            'contact_id' => $repository->contactId,
            'website_id' => $repository->websiteId,
            'name' => $repository->name,
            'address' => $repository->url,
            'provider' => $repository->provider->label(),
            'default_branch' => $repository->defaultBranch,
            'notes' => $repository->notes,
            'url' => self::link($repository->reference()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function invoice(InvoiceData $invoice, CarbonImmutable $today): array
    {
        $collectable = $invoice->status->isOutstanding() && $invoice->type === DocumentType::Invoice;

        return [
            'id' => $invoice->id,
            'title' => $invoice->title(),
            'number' => $invoice->numberText,
            'contact_id' => $invoice->contactId,
            'customer' => $invoice->customerName,
            'status' => $invoice->status->label(),
            'payment' => $collectable ? $invoice->paymentState($today)->label() : null,
            'issued_on' => $invoice->issuedOn?->toDateString(),
            'due_on' => $invoice->dueOn?->toDateString(),
            'total' => self::money($invoice->total),
            'outstanding' => $collectable ? self::money($invoice->outstanding()) : null,
            'days_left_to_send_to_sdi' => $invoice->daysLeftToSend($today),
            ...($invoice->status === InvoiceStatus::Draft ? ['lines' => Lines::present($invoice->lines)] : []),
            'url' => self::link($invoice->reference()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function quote(QuoteData $quote, CarbonImmutable $today): array
    {
        return [
            'id' => $quote->id,
            'number' => $quote->numberText,
            'contact_id' => $quote->contactId,
            'customer' => $quote->customerName,
            'subject' => $quote->subject,
            'status' => $quote->statusOn($today)->label(),
            'issued_on' => $quote->issuedOn->toDateString(),
            'valid_until' => $quote->validUntil->toDateString(),
            'total' => self::money($quote->total),
            ...($quote->status === QuoteStatus::Draft ? ['lines' => Lines::present($quote->lines)] : []),
            'url' => self::link($quote->reference()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function category(CategoryTotal $category): array
    {
        return ['name' => $category->name, 'total' => self::money($category->total), 'movements' => $category->movements];
    }
}
