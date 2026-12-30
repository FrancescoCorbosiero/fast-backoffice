<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Support;

use App\Kernel\Money\Money;
use App\Kernel\Reference;
use App\Modules\Cash\Data\AccountData;
use App\Modules\Cash\Data\CategoryTotal;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Catalog\Data\ServiceData;
use App\Modules\Contacts\Data\ContactData;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Invoicing\Data\InvoiceData;
use App\Modules\Invoicing\Enums\DocumentType;
use App\Modules\Invoicing\Enums\InvoiceStatus;
use App\Modules\Quotes\Data\QuoteData;
use App\Modules\Quotes\Enums\QuoteStatus;
use App\Modules\Websites\Data\WebsiteData;
use Carbon\CarbonImmutable;

/**
 * The records as Claude reads them: amounts as decimal strings, dates as
 * YYYY-MM-DD, and the panel page where the owner can check.
 */
final readonly class Present
{
    private const array PATHS = [
        'contact' => 'contacts',
        'website' => 'websites',
        'domain' => 'domains',
        'invoice' => 'invoices',
        'quote' => 'quotes',
        'payment_request' => 'payment-requests',
        'change_request' => 'change-requests',
    ];

    public static function money(Money $amount): string
    {
        return $amount->toDecimalString().' '.$amount->currency;
    }

    public static function link(Reference $reference): ?string
    {
        $path = self::PATHS[$reference->type] ?? null;

        return $path === null ? null : url("/admin/{$path}/{$reference->key}");
    }

    /**
     * @return array<string, mixed>
     */
    public static function contact(ContactData $contact): array
    {
        return [
            'id' => $contact->id,
            'name' => $contact->displayName,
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
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function expense(MovementData $expense, ?string $account, ?string $category): array
    {
        return [
            'id' => $expense->id,
            'description' => $expense->description,
            'amount' => self::money($expense->amount),
            'occurred_on' => $expense->occurredOn->toDateString(),
            'account' => $account,
            'category' => $category,
            'contact_id' => $expense->contactId,
            'notes' => $expense->notes,
            'can_be_corrected_here' => ! $expense->isAllocated(),
        ];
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
            'is_up' => $website->isUp,
            'notes' => $website->notes,
            'url' => self::link($website->reference()),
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
            'notes' => $domain->notes,
            'url' => self::link($domain->reference()),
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
