<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Queries;

use App\Kernel\Reference;
use App\Modules\Audit\Data\AuditEntryData;
use App\Modules\Audit\Enums\AuditChannel;
use App\Modules\Audit\Queries\AuditTrail;
use App\Modules\Calendar\Queries\Bookings;
use App\Modules\Cash\Queries\Movements;
use App\Modules\Domains\Queries\Domains;
use App\Modules\Invoicing\Queries\Invoices;
use App\Modules\Invoicing\Queries\PaymentRequests;
use App\Modules\Invoicing\Queries\RecurringInvoices;
use App\Modules\Invoicing\Queries\SupplierInvoices;
use App\Modules\Journal\Queries\Journal;
use App\Modules\Leads\Queries\Leads;
use App\Modules\Pipeline\Queries\ChangeRequests;
use App\Modules\Quotes\Queries\Quotes;
use App\Modules\Repositories\Queries\Repositories;
use App\Modules\Websites\Queries\Websites;
use Carbon\CarbonImmutable;

/**
 * The audit trail over a period, for the whole studio or for one contact:
 * the contact and every record that is theirs. An entry only names its
 * subject, so the contact's records are gathered from the modules first.
 */
final readonly class ActivityLog
{
    /** More than one contact will have in years: the limits of the lists it reads. */
    private const int ALL = 5000;

    public function __construct(
        private AuditTrail $audit,
        private Websites $websites,
        private Domains $domains,
        private Repositories $repositories,
        private Quotes $quotes,
        private Invoices $invoices,
        private PaymentRequests $paymentRequests,
        private RecurringInvoices $recurring,
        private SupplierInvoices $supplierInvoices,
        private Movements $movements,
        private Leads $leads,
        private Bookings $bookings,
        private ChangeRequests $changeRequests,
        private Journal $journal,
    ) {}

    /**
     * @return list<AuditEntryData> newest first
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to, ?int $contactId, bool $onlyClaude, int $limit): array
    {
        return $this->audit->between(
            $from,
            $to,
            $contactId === null ? null : $this->recordsOf($contactId),
            $onlyClaude ? AuditChannel::Assistant : null,
            $limit,
        );
    }

    /**
     * @return list<Reference>
     */
    private function recordsOf(int $contactId): array
    {
        $references = [Reference::to('contact', $contactId)];
        $records = [
            ...$this->websites->forContact($contactId),
            ...$this->domains->forContact($contactId),
            ...$this->repositories->forContact($contactId),
            ...$this->quotes->forContact($contactId, self::ALL),
            ...$this->invoices->forContact($contactId, self::ALL),
            ...$this->paymentRequests->forContact($contactId, self::ALL),
            ...$this->recurring->forContact($contactId),
            ...$this->supplierInvoices->forContact($contactId, self::ALL),
            ...$this->movements->forContact($contactId, self::ALL),
            ...$this->leads->forContact($contactId),
            ...$this->bookings->forContact($contactId),
            ...$this->changeRequests->forContact($contactId),
            ...$this->journal->forContact($contactId, self::ALL),
        ];

        foreach ($records as $record) {
            $references[] = $record->reference();
        }

        return $references;
    }
}
