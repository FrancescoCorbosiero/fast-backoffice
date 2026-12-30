<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Contacts\Data\ContactData;
use App\Modules\Contacts\Queries\SearchContacts;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class SearchContactsTool extends Tool
{
    protected string $name = 'search_contacts';

    protected string $title = 'Cerca clienti';

    protected string $description = 'Cerca un contatto per nome, email, telefono o partita IVA. Restituisce gli id da usare con gli altri strumenti.';

    public function __construct(private readonly SearchContacts $contacts) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'term' => $schema->string()->description('Parte del nome, email, telefono o partita IVA.')->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate(['term' => ['required', 'string', 'min:2', 'max:200']]);
        $found = $this->contacts->search(Shape::string($input, 'term'), limit: 20);

        return Response::structured(['contacts' => array_map(fn (ContactData $contact): array => Present::contact($contact), $found)]);
    }
}
