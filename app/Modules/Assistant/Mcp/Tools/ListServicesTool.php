<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Catalog\Data\ServiceData;
use App\Modules\Catalog\Queries\Services;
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

    protected string $description = 'I servizi del listino, con id, prezzo e cadenza, da usare nelle righe di un preventivo.';

    public function __construct(private readonly Services $services) {}

    public function handle(Request $request): ResponseFactory
    {
        return Response::structured(['services' => array_map(fn (ServiceData $service): array => [
            'id' => $service->id,
            'name' => $service->name,
            'description' => $service->description,
            'unit_price' => Present::money($service->unitPrice),
            'vat_percent' => $service->vatRate->toPercentString(),
            'cadence' => $service->cadence?->value,
        ], $this->services->active())]);
    }
}
