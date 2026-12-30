<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Support;

use App\Kernel\Money\VatRate;
use App\Modules\Catalog\Queries\Services;
use App\Modules\Invoicing\Data\LineInput;
use App\Modules\Settings\Queries\GetBusinessProfile;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ArrayType;
use Illuminate\Validation\ValidationException;

/**
 * The lines of a quote or an invoice as Claude writes them: a service of the
 * listino, or a description and a price. VAT follows the studio's regime.
 */
final readonly class Lines
{
    public const array RULES = [
        'lines.*' => ['array'],
        'lines.*.service_id' => ['nullable', 'integer'],
        'lines.*.description' => ['required_without:lines.*.service_id', 'nullable', 'string', 'max:1000'],
        'lines.*.quantity' => ['nullable', 'string', Rules::QUANTITY],
        'lines.*.unit_price' => ['required_without:lines.*.service_id', 'nullable', 'string', Rules::AMOUNT],
        'lines.*.vat_percent' => ['nullable', 'string', Rules::PERCENT],
    ];

    public function __construct(
        private Services $services,
        private GetBusinessProfile $profile,
    ) {}

    public static function schema(JsonSchema $schema): ArrayType
    {
        return $schema->array()->min(1)->max(50)->items($schema->object([
            'service_id' => $schema->integer()->description('Servizio del listino: dà descrizione e prezzo, che puoi sostituire.'),
            'description' => $schema->string()->description('Obbligatoria senza service_id.'),
            'quantity' => $schema->string()->description('Es. "1" o "2.5". 1 se assente.'),
            'unit_price' => $schema->string()->description('Prezzo unitario in euro senza IVA, es. "1500.00". Obbligatorio senza service_id.'),
            'vat_percent' => $schema->string()->description('Di solito da omettere: segue il regime fiscale dello studio.'),
        ]));
    }

    /**
     * @param  array<array-key, mixed>  $input  validated with RULES
     * @return list<LineInput>
     *
     * @throws ValidationException
     */
    public function build(array $input): array
    {
        $chargesVat = $this->profile->get()->regime->chargesVat();
        $lines = [];
        foreach (Shape::listOfArrays($input, 'lines') as $index => $line) {
            $lines[] = $this->line($line, $index, $chargesVat);
        }

        return $lines;
    }

    /**
     * @param  list<LineInput>  $lines
     * @return list<array<string, string>>
     */
    public static function present(array $lines): array
    {
        return array_map(fn (LineInput $line): array => [
            'description' => $line->description,
            'quantity' => $line->quantity->toDecimalString(),
            'unit_price' => Present::money($line->unitPrice),
            'vat_percent' => $line->vatRate->toPercentString(),
            'net' => Present::money($line->net()),
        ], $lines);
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
