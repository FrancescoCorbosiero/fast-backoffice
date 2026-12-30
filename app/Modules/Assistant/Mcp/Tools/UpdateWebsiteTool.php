<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Dates\Frequency;
use App\Modules\Assistant\Support\Changes;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Websites\Actions\CreateWebsite;
use App\Modules\Websites\Actions\UpdateWebsite;
use App\Modules\Websites\Data\WebsiteData;
use App\Modules\Websites\Data\WebsiteInput;
use App\Modules\Websites\Queries\Websites;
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
class UpdateWebsiteTool extends Tool
{
    protected string $name = 'update_website';

    protected string $title = 'Corregge un sito';

    protected string $description = 'Cambia i dati di un sito già presente, hosting compreso: solo i campi indicati, una stringa vuota ne svuota uno. Per collegargli un repository usa save_repository. Per sospendere o chiudere un sito serve il pannello.';

    public function __construct(
        private readonly UpdateWebsite $update,
        private readonly Websites $websites,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'website_id' => $schema->integer()->description('Id del sito, da contact_overview.')->required(),
            'name' => $schema->string(),
            'url' => $schema->string()->description('Indirizzo completo, con https://.'),
            'hosting_provider' => $schema->string(),
            'hosting_renews_on' => $schema->string()->description('Prossimo rinnovo che paga lo studio, YYYY-MM-DD.'),
            'hosting_frequency' => $schema->string()->enum(array_column(Frequency::cases(), 'value'))->description('Ogni quanto lo studio paga il rinnovo.'),
            'hosting_cost' => $schema->string()->description('Quanto costa il rinnovo allo studio, in euro. Non è il prezzo per il cliente.'),
            'hosting_account_id' => $schema->integer()->description('Conto da cui si paga il rinnovo, da list_accounts. 0 per toglierlo.'),
            'uptime_enabled' => $schema->boolean()->description('Controlla che il sito sia raggiungibile.'),
            'notes' => $schema->string()->description('Sostituisce le note presenti.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'website_id' => ['required', 'integer'],
            'name' => ['nullable', 'string', 'max:200'],
            'url' => ['nullable', 'string', 'max:255'],
            'hosting_provider' => ['nullable', 'string', 'max:200'],
            'hosting_renews_on' => ['nullable', Rules::DATE],
            'hosting_frequency' => ['nullable', Rule::enum(Frequency::class)],
            'hosting_cost' => ['nullable', 'string', Rules::AMOUNT],
            'hosting_account_id' => ['nullable', 'integer'],
            'uptime_enabled' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], Rules::MESSAGES);

        $website = $this->websites->find(Shape::int($input, 'website_id'))
            ?? throw ValidationException::withMessages(['website_id' => 'Questo sito non esiste.']);
        $current = self::fields($website);
        // The start of the hosting stays out: the use case keeps it unless the renewal moves.
        $new = WebsiteInput::fromArray([
            ...Changes::merge($current, $input),
            'contact_id' => $website->contactId,
            'hosting_category_id' => $website->hostingCategoryId,
        ]);

        $host = CreateWebsite::host($new->url);
        $other = $host === null || $host === $website->host ? null : $this->websites->byHost($host);
        if ($other !== null) {
            throw ValidationException::withMessages(['url' => "Il sito {$other->host} è già registrato (id {$other->id})."]);
        }

        $updated = $this->update->update($website->id, $new);

        return Response::structured([
            'website' => Present::website($updated),
            'changes' => Changes::between($current, self::fields($updated)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(WebsiteData $website): array
    {
        return [
            'name' => $website->name,
            'url' => $website->url,
            'hosting_provider' => $website->hostingProvider,
            'hosting_renews_on' => $website->hostingRenewsOn?->toDateString(),
            'hosting_frequency' => $website->hostingFrequency?->value,
            'hosting_cost' => $website->hostingCost?->toDecimalString(),
            'hosting_account_id' => $website->hostingAccountId,
            'uptime_enabled' => $website->uptimeEnabled,
            'notes' => $website->notes,
        ];
    }
}
