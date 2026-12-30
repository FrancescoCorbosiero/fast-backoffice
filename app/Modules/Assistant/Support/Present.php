<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Support;

use App\Kernel\Money\Money;
use App\Kernel\Reference;
use App\Modules\Cash\Data\CategoryTotal;
use App\Modules\Contacts\Data\ContactData;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Invoicing\Data\InvoiceData;
use App\Modules\Invoicing\Enums\DocumentType;
use App\Modules\Quotes\Data\QuoteData;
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
            'hosting_renews_on' => $website->hostingRenewsOn?->toDateString(),
            'is_up' => $website->isUp,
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
