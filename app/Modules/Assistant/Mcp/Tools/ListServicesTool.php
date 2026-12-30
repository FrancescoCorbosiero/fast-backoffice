<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Catalog\Data\ServiceData;
use App\Modules\Catalog\Queries\Services;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListServicesTool extends Tool
{
    protected string $name = 'list_services';

    protected string $title = 'Listino servizi';

    protected string $description = 'I servizi del listino, con id, prezzo e cadenza, da usare nelle righe di un preventivo o di una fattura.';

    public function __construct(private readonly Services $services) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['include_inactive' => $schema->boolean()->description('Anche i servizi disattivati.')];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate(['include_inactive' => ['nullable', 'boolean']]);
        $services = Shape::bool($input, 'include_inactive') ? $this->services->all() : $this->services->active();

        return Response::structured(['services' => array_map(fn (ServiceData $service): array => Present::service($service), $services)]);
    }
}
