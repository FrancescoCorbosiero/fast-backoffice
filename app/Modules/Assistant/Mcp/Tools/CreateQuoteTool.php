<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Money\VatRate;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Catalog\Queries\Services;
use App\Modules\Invoicing\Data\LineInput;
use App\Modules\Quotes\Actions\CreateQuote;
use App\Modules\Quotes\Data\QuoteInput;
use App\Modules\Settings\Queries\GetBusinessProfile;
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
class CreateQuoteTool extends Tool
{
    protected string $name = 'create_quote';

    protected string $title = 'Crea un preventivo';

    protected string $description = 'Crea un preventivo in bozza e gli assegna il numero. Non lo invia: il titolare lo controlla e lo invia dal pannello. Ogni riga ha un servizio del listino (service_id) oppure descrizione e prezzo.';

    public function __construct(
        private readonly CreateQuote $create,
        private readonly Services $services,
        private readonly GetBusinessProfile $profile,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->integer()->description('Id del cliente, da search_contacts.')->required(),
            'subject' => $schema->string()->description('Oggetto del preventivo.')->required(),
            'lines' => $schema->array()->min(1)->max(50)->items($schema->object([
                'service_id' => $schema->integer()->description('Servizio del listino: dà descrizione e prezzo, che puoi sostituire.'),
                'description' => $schema->string()->description('Obbligatoria senza service_id.'),
                'quantity' => $schema->string()->description('Es. "1" o "2.5". 1 se assente.'),
                'unit_price' => $schema->string()->description('Prezzo unitario in euro senza IVA, es. "1500.00". Obbligatorio senza service_id.'),
                'vat_percent' => $schema->string()->description('Di solito da omettere: segue il regime fiscale dello studio.'),
            ]))->required(),
            'valid_until' => $schema->string()->description('YYYY-MM-DD. 30 giorni da oggi se assente.'),
            'notes' => $schema->string()->description('Note stampate sul preventivo, che il cliente legge.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'contact_id' => ['required', 'integer'],
            'subject' => ['required', 'string', 'max:200'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*' => ['array'],
            'lines.*.service_id' => ['nullable', 'integer'],
            'lines.*.description' => ['required_without:lines.*.service_id', 'nullable', 'string', 'max:1000'],
            'lines.*.quantity' => ['nullable', 'string', Rules::QUANTITY],
            'lines.*.unit_price' => ['required_without:lines.*.service_id', 'nullable', 'string', Rules::AMOUNT],
            'lines.*.vat_percent' => ['nullable', 'string', Rules::PERCENT],
            'valid_until' => ['nullable', Rules::DATE],
            'notes' => ['nullable', 'string', 'max:5000'],
        ], Rules::MESSAGES);

        $chargesVat = $this->profile->get()->regime->chargesVat();
        $lines = [];
        foreach (Shape::listOfArrays($input, 'lines') as $index => $line) {
            $lines[] = $this->line($line, (int) $index, $chargesVat);
        }
        $validUntil = Shape::nullableString($input, 'valid_until');

        $quote = $this->create->create(new QuoteInput(
            contactId: Shape::int($input, 'contact_id'),
            lines: $lines,
            validUntil: $validUntil === null ? null : CarbonImmutable::parse($validUntil)->startOfDay(),
            subject: Shape::string($input, 'subject'),
            notes: Shape::nullableString($input, 'notes'),
        ));

        return Response::structured([
            'quote' => Present::quote($quote, Date::today()),
            'lines' => array_map(fn (LineInput $line): array => [
                'description' => $line->description,
                'quantity' => $line->quantity->toDecimalString(),
                'unit_price' => Present::money($line->unitPrice),
                'vat_percent' => $line->vatRate->toPercentString(),
                'net' => Present::money($line->net()),
            ], $quote->lines),
            'next_step' => 'Il preventivo è in bozza: va controllato e inviato dal pannello.',
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $line
     */
    private function line(array $line, int $index, bool $chargesVat): LineInput
    {
        $template = ['description' => '', 'quantity' => '1', 'unit_price' => '0', 'vat_basis_points' => VatRate::percent(22)->basisPoints, 'natura' => null];

        if (isset($line['service_id'])) {
            $service = $this->services->find(Shape::int($line, 'service_id'));

            if ($service === null || ! $service->isActive) {
                throw ValidationException::withMessages(["lines.{$index}.service_id" => 'Questo servizio non è nel listino.']);
            }
            $template = $service->lineTemplate();
        }

        if (! $chargesVat) {
            $template['vat_basis_points'] = 0;
            $template['natura'] = null;
        }

        $percent = Shape::nullableString($line, 'vat_percent');
        if ($percent !== null) {
            $template['vat_basis_points'] = VatRate::fromPercentString($percent)->basisPoints;
        }

        return LineInput::fromArray([
            ...$template,
            'description' => Shape::nullableString($line, 'description') ?? $template['description'],
            'quantity' => Shape::nullableString($line, 'quantity') ?? $template['quantity'],
            'unit_price' => Shape::nullableString($line, 'unit_price') ?? $template['unit_price'],
        ]);
    }
}
