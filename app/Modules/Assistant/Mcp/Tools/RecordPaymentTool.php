<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Money\Money;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Queries\Accounts;
use App\Modules\Invoicing\Actions\RecordPayment;
use App\Modules\Invoicing\Data\PaymentInput;
use App\Modules\Invoicing\Queries\FindInvoice;
use App\Modules\Invoicing\Queries\InvoicePayments;
use App\Modules\Settings\Queries\GetSdiSettings;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class RecordPaymentTool extends Tool
{
    protected string $name = 'record_payment';

    protected string $title = 'Registra un incasso';

    protected string $description = 'Segna una fattura emessa come saldata, o registra un acconto, creando il movimento in cassa. Non invia nulla a SdI. Un incasso sbagliato si toglie dal pannello.';

    public function __construct(
        private readonly RecordPayment $record,
        private readonly FindInvoice $invoices,
        private readonly InvoicePayments $payments,
        private readonly Accounts $accounts,
        private readonly GetSdiSettings $sdi,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'invoice_id' => $schema->integer()->description('Id della fattura, da find_invoices.')->required(),
            'paid_on' => $schema->string()->description('Giorno in cui è arrivato il denaro, YYYY-MM-DD.')->required(),
            'account_id' => $schema->integer()->description('Conto su cui è arrivato, da list_accounts.')->required(),
            'amount' => $schema->string()->description('In euro, es. "250.00". Tutto il residuo se assente.'),
            'confirm_repeated' => $schema->boolean()->description('Solo se il titolare conferma due incassi distinti con stesso importo e stesso giorno.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'invoice_id' => ['required', 'integer'],
            'paid_on' => ['required', Rules::DATE],
            'account_id' => ['required', 'integer'],
            'amount' => ['nullable', 'string', Rules::AMOUNT],
            'confirm_repeated' => ['nullable', 'boolean'],
        ], Rules::MESSAGES);

        $today = Date::today();
        $paidOn = CarbonImmutable::parse(Shape::string($input, 'paid_on'))->startOfDay();
        $invoice = $this->invoices->byId(Shape::int($input, 'invoice_id'))
            ?? throw ValidationException::withMessages(['invoice_id' => 'Questa fattura non esiste.']);
        $account = $this->accounts->find(Shape::int($input, 'account_id'));

        if ($account === null || ! $account->isActive) {
            throw ValidationException::withMessages(['account_id' => 'Questo conto non esiste o non è attivo.']);
        }
        if ($paidOn->greaterThan($today)) {
            throw ValidationException::withMessages(['paid_on' => 'Un incasso non può avere una data futura.']);
        }
        if ($invoice->status->isOutstanding() && $invoice->outstanding()->isZero()) {
            throw ValidationException::withMessages(['invoice_id' => 'Questa fattura risulta già saldata.']);
        }

        $amount = Shape::nullableString($input, 'amount');
        $amount = $amount === null ? $invoice->outstanding() : Money::fromDecimal($amount, $invoice->currency);

        if (! Shape::bool($input, 'confirm_repeated')) {
            foreach ($this->payments->forInvoice($invoice->id) as $payment) {
                if ($payment->paidOn->isSameDay($paidOn) && $payment->amount->equals($amount)) {
                    throw ValidationException::withMessages(['amount' => 'C\'è già un incasso con lo stesso importo e lo stesso giorno. Se è un altro, conferma con confirm_repeated.']);
                }
            }
        }

        $invoice = $this->record->record($invoice->id, new PaymentInput($amount, $paidOn, $account->id));

        return Response::structured([
            'recorded' => Present::money($amount),
            'account' => $account->name,
            'invoice' => Present::invoice($invoice, $today),
            'sdi' => match (true) {
                ! $invoice->status->canBeSent() => 'Nessun invio a SdI da fare.',
                $this->sdi->get()->autoSend => 'L\'invio automatico a SdI è attivo: non caricarla anche dal portale.',
                default => 'Da inviare a SdI dal portale. Dopo l\'invio, segnala come inviata dal pannello.',
            },
        ]);
    }
}
