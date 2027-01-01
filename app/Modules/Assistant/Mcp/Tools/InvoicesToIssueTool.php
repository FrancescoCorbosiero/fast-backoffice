<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Invoicing\Data\PendingInvoice;
use App\Modules\Invoicing\Queries\PendingInvoices;
use App\Modules\Invoicing\Queries\SuggestedNumbers;
use Illuminate\Support\Facades\Date;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class InvoicesToIssueTool extends Tool
{
    protected string $name = 'invoices_to_issue';

    protected string $title = 'Fatture da emettere';

    protected string $description = 'Che cosa resta da fatturare oggi, dal più urgente: le entrate in cassa senza fattura e le fatture emesse nel gestionale ma non ancora inviate a SdI, con il termine e i giorni rimasti (negativi se in ritardo). suggested_number è il numero da scrivere sul portale, nell\'ordine della lista: segue l\'ultimo registrato qui, quindi il titolare lo confronta con l\'ultimo del portale. È null se manca il cliente o il suo codice.';

    public function __construct(private readonly PendingInvoices $pending, private readonly SuggestedNumbers $numbers) {}

    public function handle(Request $request): ResponseFactory
    {
        $today = Date::today();
        $all = $this->pending->all();
        $numbers = $this->numbers->for($all, $today);

        return Response::structured([
            'today' => $today->toDateString(),
            'rule' => 'Entro 12 giorni dall\'incasso, senza slittamenti per sabati e festivi.',
            'invoices' => array_map(fn (PendingInvoice $pending): array => [
                'to_do' => $pending->isIssued() ? 'send_to_sdi' : 'issue',
                $pending->isIssued() ? 'invoice_id' : 'income_id' => (int) $pending->reference->key,
                'customer' => $pending->customerName,
                'contact_id' => $pending->contactId,
                'description' => $pending->description,
                'amount' => Present::money($pending->amount),
                $pending->isIssued() ? 'issued_on' : 'received_on' => $pending->operationOn->toDateString(),
                ...($pending->isIssued() ? [] : ['suggested_number' => $numbers[$pending->reference->toString()] ?? null]),
                'deadline' => $pending->deadline()->toDateString(),
                'days_left' => $pending->daysLeft($today),
                'url' => Present::link($pending->paymentRequest ?? $pending->reference),
            ], $all),
        ]);
    }
}
