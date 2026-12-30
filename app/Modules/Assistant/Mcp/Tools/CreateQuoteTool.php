<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Lines;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Quotes\Actions\CreateQuote;
use App\Modules\Quotes\Data\QuoteInput;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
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

    protected string $description = 'Crea un preventivo in bozza e gli assegna il numero. Non lo invia: il titolare lo controlla e lo invia dal pannello. Ogni riga ha un servizio del listino (service_id) oppure descrizione e prezzo. Prima di creare proponi anche: validità e note per il cliente.';

    public function __construct(
        private readonly CreateQuote $create,
        private readonly Lines $lines,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->integer()->description('Id del cliente, da search_contacts.')->required(),
            'subject' => $schema->string()->description('Oggetto del preventivo.')->required(),
            'lines' => Lines::schema($schema)->required(),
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
            ...Lines::RULES,
            'valid_until' => ['nullable', Rules::DATE],
            'notes' => ['nullable', 'string', 'max:5000'],
        ], Rules::MESSAGES);

        $validUntil = Shape::nullableString($input, 'valid_until');

        $quote = $this->create->create(new QuoteInput(
            contactId: Shape::int($input, 'contact_id'),
            lines: $this->lines->build($input),
            validUntil: $validUntil === null ? null : CarbonImmutable::parse($validUntil)->startOfDay(),
            subject: Shape::string($input, 'subject'),
            notes: Shape::nullableString($input, 'notes'),
        ));

        return Response::structured([
            'quote' => Present::quote($quote, Date::today()),
            'next_step' => 'Il preventivo è in bozza: va controllato e inviato dal pannello.',
        ]);
    }
}
