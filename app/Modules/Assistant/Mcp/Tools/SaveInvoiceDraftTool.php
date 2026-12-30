<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Lines;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Contacts\Data\ContactData;
use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Invoicing\Actions\CreateDraft;
use App\Modules\Invoicing\Actions\UpdateDraft;
use App\Modules\Invoicing\Data\DraftInput;
use App\Modules\Invoicing\Data\InvoiceData;
use App\Modules\Invoicing\Data\LineInput;
use App\Modules\Invoicing\Enums\DocumentType;
use App\Modules\Invoicing\Enums\InvoiceStatus;
use App\Modules\Invoicing\Queries\DocumentFigures;
use App\Modules\Invoicing\Queries\FindInvoice;
use App\Modules\Invoicing\Queries\Invoices;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class SaveInvoiceDraftTool extends Tool
{
    protected string $name = 'save_invoice_draft';

    protected string $title = 'Prepara una fattura in bozza';

    protected string $description = 'Crea una fattura in bozza, senza numero, oppure ne corregge una se passi invoice_id: cambiano solo i campi indicati, e le righe, se passate, sostituiscono tutte quelle presenti. Non emette e non invia nulla. Una fattura emessa non si modifica più. Prima di creare proponi anche: giorni per pagare e note per il cliente.';

    public function __construct(
        private readonly CreateDraft $create,
        private readonly UpdateDraft $update,
        private readonly FindInvoice $find,
        private readonly Invoices $invoices,
        private readonly FindContact $contacts,
        private readonly DocumentFigures $figures,
        private readonly Lines $lines,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'invoice_id' => $schema->integer()->description('Solo per correggere una bozza esistente, da find_invoices.'),
            'contact_id' => $schema->integer()->description('Id del cliente, da search_contacts. Obbligatorio per una nuova bozza.'),
            'lines' => Lines::schema($schema)->description('Tutte le righe della fattura. Obbligatorie per una nuova bozza.'),
            'payment_terms_days' => $schema->integer()->min(0)->max(365)->description('Giorni per pagare dall\'emissione. Quelli delle impostazioni se assente.'),
            'notes' => $schema->string()->description('Note stampate sulla fattura, che il cliente legge. Una stringa vuota le toglie.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'invoice_id' => ['nullable', 'integer'],
            'contact_id' => ['required_without:invoice_id', 'nullable', 'integer'],
            'lines' => ['required_without:invoice_id', 'nullable', 'array', 'min:1', 'max:50'],
            ...Lines::RULES,
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ], Rules::MESSAGES);

        $draft = isset($input['invoice_id']) ? $this->draft(Shape::int($input, 'invoice_id')) : null;
        $customer = $this->customer(isset($input['contact_id']) ? Shape::int($input, 'contact_id') : ($draft->contactId ?? 0));
        $lines = isset($input['lines']) ? $this->lines->build($input) : ($draft->lines ?? []);
        $content = new DraftInput(
            contactId: $customer->id,
            lines: $lines,
            paymentTermsDays: isset($input['payment_terms_days']) ? Shape::int($input, 'payment_terms_days') : $draft?->paymentTermsDays,
            notes: isset($input['notes']) ? Shape::nullableString($input, 'notes') : $draft?->notes,
        );

        if ($draft === null) {
            $this->refuseTwin($customer->id, $lines);
        }
        $saved = $draft === null ? $this->create->create($content) : $this->update->update($draft->id, $content);

        return Response::structured([
            'created' => $draft === null,
            'invoice' => [
                ...Present::invoice($saved, Date::today()),
                'payment_terms_days' => $saved->paymentTermsDays,
                'notes' => $saved->notes,
                'total' => Present::money($this->figures->ofDraft($saved)->total),
            ],
            'missing_for_invoicing' => Present::missingForInvoicing($customer),
            'next_step' => 'La fattura è una bozza senza numero: per emetterla serve il pannello.',
        ]);
    }

    private function draft(int $id): InvoiceData
    {
        $invoice = $this->find->byId($id) ?? throw ValidationException::withMessages(['invoice_id' => 'Questa fattura non esiste.']);

        if ($invoice->status !== InvoiceStatus::Draft) {
            throw ValidationException::withMessages(['invoice_id' => "La fattura {$invoice->numberText} non è una bozza: non si modifica da qui."]);
        }
        if ($invoice->type !== DocumentType::Invoice) {
            throw ValidationException::withMessages(['invoice_id' => 'Una nota di credito si modifica dal pannello.']);
        }

        return $invoice;
    }

    private function customer(int $id): ContactData
    {
        return $this->contacts->resolve($id) ?? throw ValidationException::withMessages(['contact_id' => 'Questo cliente non esiste.']);
    }

    /**
     * A repeated call would leave a second draft that only the panel can delete.
     *
     * @param  list<LineInput>  $lines
     */
    private function refuseTwin(int $contactId, array $lines): void
    {
        $content = array_map(fn (LineInput $line): array => $line->toArray(), $lines);

        foreach ($this->invoices->search(contactId: $contactId, status: InvoiceStatus::Draft, limit: 50) as $other) {
            if (array_map(fn (LineInput $line): array => $line->toArray(), $other->lines) === $content) {
                throw ValidationException::withMessages(['lines' => "C'è già una bozza con le stesse righe per questo cliente (id {$other->id})."]);
            }
        }
    }
}
