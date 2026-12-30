<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Queries;

use App\Kernel\Dates\Months;
use App\Kernel\Money\Money;
use App\Modules\Invoicing\Data\InvoiceData;
use App\Modules\Invoicing\Enums\DocumentType;
use App\Modules\Invoicing\Enums\InvoiceStatus;
use App\Modules\Invoicing\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;

final readonly class Invoices
{
    private string $currency;

    public function __construct(Repository $config)
    {
        $currency = $config->get('backoffice.currency');
        $this->currency = is_string($currency) ? $currency : 'EUR';
    }

    /**
     * Invoices and credit notes issued in a period, drafts, rejected and void ones left out.
     *
     * @return list<InvoiceData> oldest first
     */
    public function issuedBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->map(Invoice::query()
            ->whereNotIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Void->value, InvoiceStatus::Rejected->value])
            ->whereBetween('issued_on', [$from->toDateString(), $to->toDateString()])
            ->orderBy('issued_on')->orderBy('id')->get()->all());
    }

    /**
     * What issued credit notes take off these invoices: an invoice credited
     * in full is owed nothing, though no payment was recorded.
     *
     * @param  list<int>  $invoiceIds
     * @return array<int, Money> by invoice id, only those with a credit note
     */
    public function creditedAmounts(array $invoiceIds): array
    {
        $rows = Invoice::query()->toBase()
            ->selectRaw('related_invoice_id, sum(total_cents) as total')
            ->where('type', DocumentType::CreditNote->value)
            ->whereIn('related_invoice_id', $invoiceIds)
            ->whereNotIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Void->value, InvoiceStatus::Rejected->value])
            ->groupBy('related_invoice_id')
            ->pluck('total', 'related_invoice_id');

        $credited = [];
        foreach ($rows as $invoiceId => $total) {
            $credited[(int) $invoiceId] = new Money(is_numeric($total) ? (int) $total : 0, $this->currency);
        }

        return $credited;
    }

    /**
     * @param  ?string  $number  part of the number, as printed
     * @return list<InvoiceData> newest first, drafts on top
     */
    public function search(?int $contactId = null, ?string $number = null, ?InvoiceStatus $status = null, int $limit = 20): array
    {
        return $this->map(Invoice::query()
            ->when($contactId !== null, fn (Builder $query): Builder => $query->where('contact_id', $contactId))
            ->when($number !== null, fn (Builder $query): Builder => $query->whereLike('number_text', '%'.$number.'%'))
            ->when($status !== null, fn (Builder $query): Builder => $query->where('status', $status))
            ->orderByRaw('issued_on desc nulls first')->orderByDesc('id')->limit($limit)->get()->all());
    }

    /**
     * @return list<InvoiceData> newest first
     */
    public function forContact(int $contactId, int $limit = 100): array
    {
        return $this->map(Invoice::query()->where('contact_id', $contactId)->orderByDesc('issued_on')->orderByDesc('id')->limit($limit)->get()->all());
    }

    /**
     * Issued invoices that haven't reached SdI, oldest first: the 12-day
     * countdown (sdi.md §3).
     *
     * @return list<InvoiceData>
     */
    public function toSend(): array
    {
        return $this->map(Invoice::query()->where('status', InvoiceStatus::Issued->value)->orderBy('issued_on')->orderBy('id')->get()->all());
    }

    /**
     * @return list<InvoiceData> oldest first
     */
    public function withStatus(InvoiceStatus $status): array
    {
        return $this->map(Invoice::query()->where('status', $status->value)->orderBy('issued_on')->orderBy('id')->get()->all());
    }

    /**
     * What clients still owe on issued invoices, by due date.
     *
     * @return list<InvoiceData>
     */
    public function receivables(): array
    {
        return $this->map(Invoice::query()->outstanding()->where('type', DocumentType::Invoice->value)->orderBy('due_on')->orderBy('id')->get()->all());
    }

    /**
     * The stamp duty the Agenzia will compute for a quarter: how many
     * invoices owed it and the amount (sdi.md §7).
     *
     * @return array{count: int, total: Money}
     */
    public function stampDutyQuarter(int $year, int $quarter): array
    {
        $from = CarbonImmutable::parse(sprintf('%d-%02d-01', $year, ($quarter - 1) * 3 + 1));
        $to = Months::add($from, 2)->endOfMonth();

        $count = Invoice::query()
            ->whereNotIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Void->value, InvoiceStatus::Rejected->value])
            ->whereBetween('issued_on', [$from->toDateString(), $to->toDateString()])
            ->whereRaw("(totals->>'stamp_duty_due')::boolean = true")
            ->count();

        return ['count' => $count, 'total' => new Money($count * 200, $this->currency)];
    }

    /**
     * @param  array<int, Invoice>  $invoices
     * @return list<InvoiceData>
     */
    private function map(array $invoices): array
    {
        return array_values(array_map(fn (Invoice $invoice): InvoiceData => $invoice->toData(), $invoices));
    }
}
