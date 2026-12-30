<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Dates\Frequency;
use App\Kernel\Vat\Natura;
use App\Modules\Assistant\Support\Changes;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Catalog\Actions\SaveService;
use App\Modules\Catalog\Data\ServiceData;
use App\Modules\Catalog\Data\ServiceInput;
use App\Modules\Catalog\Queries\Services;
use App\Modules\Settings\Queries\GetBusinessProfile;
use App\Modules\Settings\Queries\GetInvoiceDefaults;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class SaveServiceTool extends Tool
{
    protected string $name = 'save_service';

    protected string $title = 'Crea o corregge un servizio del listino';

    protected string $description = 'Aggiunge un servizio al listino, oppure ne corregge uno se passi service_id: cambiano solo i campi indicati. Il prezzo lo decide il titolare: non proporlo tu. I documenti già scritti non cambiano. Un servizio non si elimina, si disattiva. Prima di creare proponi anche: cadenza e testo per il cliente.';

    public function __construct(
        private readonly SaveService $save,
        private readonly Services $services,
        private readonly GetBusinessProfile $profile,
        private readonly GetInvoiceDefaults $defaults,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'service_id' => $schema->integer()->description('Solo per correggere un servizio esistente, da list_services.'),
            'name' => $schema->string()->description('Obbligatorio per un nuovo servizio.'),
            'unit_price' => $schema->string()->description('Prezzo in euro senza IVA, es. "24.00", per la cadenza indicata. Obbligatorio per un nuovo servizio.'),
            'description' => $schema->string()->description('Testo che il cliente legge sul documento, sotto il nome.'),
            'cadence' => $schema->string()->enum([...array_column(Frequency::cases(), 'value'), 'once'])->description('once: una tantum. Una tantum se assente su un nuovo servizio.'),
            'is_active' => $schema->boolean(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'service_id' => ['nullable', 'integer'],
            'name' => ['required_without:service_id', 'nullable', 'string', 'max:120'],
            'unit_price' => ['required_without:service_id', 'nullable', 'string', Rules::AMOUNT],
            'description' => ['nullable', 'string', 'max:1000'],
            'cadence' => ['nullable', Rule::in([...array_column(Frequency::cases(), 'value'), 'once'])],
            'is_active' => ['nullable', 'boolean'],
        ], Rules::MESSAGES);

        $existing = isset($input['service_id'])
            ? ($this->services->find(Shape::int($input, 'service_id')) ?? throw ValidationException::withMessages(['service_id' => 'Questo servizio non esiste.']))
            : null;
        $current = $existing === null ? $this->blank() : self::fields($existing);
        $new = Changes::merge($current, Rules::withoutBlank($input, ['unit_price', 'cadence']));

        foreach ($this->services->all() as $service) {
            if ($service->id !== $existing?->id && mb_strtolower($service->name) === mb_strtolower(trim(Shape::string($new, 'name')))) {
                throw ValidationException::withMessages(['name' => "Nel listino c'è già un servizio con questo nome (id {$service->id})."]);
            }
        }

        $saved = $this->save->save(ServiceInput::fromArray($new), $existing?->id);

        return Response::structured([
            'created' => $existing === null,
            'service' => Present::service($saved),
            'changes' => $existing === null ? [] : Changes::between($current, self::fields($saved)),
        ]);
    }

    /**
     * A new service carries the VAT of the studio's regime.
     *
     * @return array<string, mixed>
     */
    private function blank(): array
    {
        $chargesVat = $this->profile->get()->regime->chargesVat();

        return [
            'name' => null,
            'description' => null,
            'unit_price' => null,
            'vat_percent' => $chargesVat ? '22' : '0',
            'natura' => $chargesVat ? null : ($this->defaults->get()->defaultNatura ?? Natura::N2_2)->value,
            'cadence' => 'once',
            'is_active' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(ServiceData $service): array
    {
        return [
            'name' => $service->name,
            'description' => $service->description,
            'unit_price' => $service->unitPrice->toDecimalString(),
            'vat_percent' => $service->vatRate->toPercentString(),
            'natura' => $service->natura?->value,
            'cadence' => $service->cadence->value ?? 'once',
            'is_active' => $service->isActive,
        ];
    }
}
