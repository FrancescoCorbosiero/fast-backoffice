<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Lines;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Quotes\Actions\UpdateQuote;
use App\Modules\Quotes\Data\QuoteInput;
use App\Modules\Quotes\Enums\QuoteStatus;
use App\Modules\Quotes\Queries\FindQuote;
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
class UpdateQuoteTool extends Tool
{
    protected string $name = 'update_quote';

    protected string $title = 'Corregge un preventivo in bozza';

    protected string $description = 'Cambia un preventivo ancora in bozza: solo i campi indicati. Le righe, se passate, sostituiscono tutte quelle presenti. Un preventivo già inviato si modifica dal pannello.';

    public function __construct(
        private readonly UpdateQuote $update,
        private readonly FindQuote $quotes,
        private readonly Lines $lines,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'quote_id' => $schema->integer()->description('Id del preventivo, da contact_overview.')->required(),
            'subject' => $schema->string(),
            'lines' => Lines::schema($schema)->description('Tutte le righe del preventivo, non solo quelle cambiate.'),
            'valid_until' => $schema->string()->description('YYYY-MM-DD.'),
            'notes' => $schema->string()->description('Note stampate sul preventivo, che il cliente legge. Una stringa vuota le toglie.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'quote_id' => ['required', 'integer'],
            'subject' => ['nullable', 'string', 'max:200'],
            'lines' => ['nullable', 'array', 'min:1', 'max:50'],
            ...Lines::RULES,
            'valid_until' => ['nullable', Rules::DATE],
            'notes' => ['nullable', 'string', 'max:5000'],
        ], Rules::MESSAGES);

        $quote = $this->quotes->byId(Shape::int($input, 'quote_id'))
            ?? throw ValidationException::withMessages(['quote_id' => 'Questo preventivo non esiste.']);

        if ($quote->status !== QuoteStatus::Draft) {
            throw ValidationException::withMessages(['quote_id' => 'Questo preventivo non è più in bozza: si modifica dal pannello.']);
        }

        $validUntil = Shape::nullableString($input, 'valid_until');
        $before = $quote->total;
        $quote = $this->update->update($quote->id, new QuoteInput(
            contactId: $quote->contactId,
            lines: isset($input['lines']) ? $this->lines->build($input) : $quote->lines,
            validUntil: $validUntil === null ? null : CarbonImmutable::parse($validUntil)->startOfDay(),
            subject: Shape::nullableString($input, 'subject') ?? $quote->subject,
            notes: isset($input['notes']) ? Shape::nullableString($input, 'notes') : $quote->notes,
        ));

        return Response::structured([
            'quote' => Present::quote($quote, Date::today()),
            'total_before' => Present::money($before),
        ]);
    }
}
