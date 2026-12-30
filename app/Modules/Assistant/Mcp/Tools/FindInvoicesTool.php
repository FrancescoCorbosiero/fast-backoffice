<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Invoicing\Data\InvoiceData;
use App\Modules\Invoicing\Enums\InvoiceStatus;
use App\Modules\Invoicing\Queries\Invoices;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class FindInvoicesTool extends Tool
{
    protected string $name = 'find_invoices';

    protected string $title = 'Cerca fatture';

    protected string $description = 'Trova fatture e note di credito per cliente, numero o stato. Senza filtri, le ultime. Restituisce al massimo 30 documenti.';

    public function __construct(private readonly Invoices $invoices) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->integer()->description('Id del cliente, da search_contacts.'),
            'number' => $schema->string()->description('Il numero stampato sulla fattura, o una sua parte.'),
            'status' => $schema->string()->enum(array_column(InvoiceStatus::cases(), 'value'))->description('draft: bozza. issued: emessa, non ancora inviata a SdI. sent_manually: inviata dal portale.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'contact_id' => ['nullable', 'integer'],
            'number' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', Rule::enum(InvoiceStatus::class)],
        ]);
        $today = Date::today();
        $found = $this->invoices->search(
            contactId: isset($input['contact_id']) ? Shape::int($input, 'contact_id') : null,
            number: Shape::nullableString($input, 'number'),
            status: InvoiceStatus::tryFrom(Shape::string($input, 'status')),
            limit: 30,
        );

        return Response::structured(['invoices' => array_map(fn (InvoiceData $invoice): array => Present::invoice($invoice, $today), $found)]);
    }
}
