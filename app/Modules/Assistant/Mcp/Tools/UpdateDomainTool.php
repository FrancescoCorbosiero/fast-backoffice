<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Changes;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Queries\Accounts;
use App\Modules\Domains\Actions\UpdateDomain;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Domains\Data\DomainInput;
use App\Modules\Domains\Queries\Domains;
use App\Modules\Websites\Queries\Websites;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class UpdateDomainTool extends Tool
{
    protected string $name = 'update_domain';

    protected string $title = 'Corregge un dominio';

    protected string $description = 'Cambia i dati di un dominio già presente: solo i campi indicati, una stringa vuota ne svuota uno. Con auto_renew, costo e conto il rinnovo si registra da solo alla scadenza: se manca il conto, proponilo. Un rinnovo pagato si registra con log_domain_renewal, non spostando la scadenza qui.';

    public function __construct(
        private readonly UpdateDomain $update,
        private readonly Domains $domains,
        private readonly Websites $websites,
        private readonly Accounts $accounts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'domain_id' => $schema->integer()->description('Id del dominio, da contact_overview.')->required(),
            'name' => $schema->string()->description('Es. esempio.it, senza https://.'),
            'website_id' => $schema->integer()->description('Sito dello stesso cliente a cui collegarlo. 0 per scollegarlo.'),
            'registrar' => $schema->string(),
            'registered_on' => $schema->string()->description('YYYY-MM-DD.'),
            'expires_on' => $schema->string()->description('Scadenza, YYYY-MM-DD.'),
            'renewal_months' => $schema->integer()->min(1)->max(120)->description('Ogni quanti mesi si rinnova.'),
            'auto_renew' => $schema->boolean()->description('Il registrar lo rinnova da solo. Obbligatorio quando si indica il primo costo: può essere un valore mai verificato, chiedi conferma al titolare.'),
            'renewal_cost' => $schema->string()->description('Costo del rinnovo in euro, es. "12.50". Solo se lo paga lo studio.'),
            'account_id' => $schema->integer()->description('Conto da cui si paga il rinnovo, da list_accounts. 0 per toglierlo.'),
            'notes' => $schema->string()->description('Sostituisce le note presenti.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'domain_id' => ['required', 'integer'],
            'name' => ['nullable', 'string', 'max:253'],
            'website_id' => ['nullable', 'integer'],
            'registrar' => ['nullable', 'string', 'max:200'],
            'registered_on' => ['nullable', Rules::DATE],
            'expires_on' => ['nullable', Rules::DATE],
            'renewal_months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'auto_renew' => ['nullable', 'boolean'],
            'renewal_cost' => ['nullable', 'string', Rules::AMOUNT],
            'account_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], Rules::MESSAGES);

        $domain = $this->domains->find(Shape::int($input, 'domain_id'))
            ?? throw ValidationException::withMessages(['domain_id' => 'Questo dominio non esiste.']);
        $websiteId = Shape::int($input, 'website_id');

        if ($websiteId > 0 && $this->websites->find($websiteId)?->contactId !== $domain->contactId) {
            throw ValidationException::withMessages(['website_id' => 'Questo sito non esiste o è di un altro cliente.']);
        }
        if (Shape::int($input, 'account_id') > 0 && $this->accounts->find(Shape::int($input, 'account_id')) === null) {
            throw ValidationException::withMessages(['account_id' => 'Questo conto non esiste.']);
        }

        if (! $domain->hasPaidRenewal() && Shape::nullableString($input, 'renewal_cost') !== null && ! isset($input['auto_renew'])) {
            throw ValidationException::withMessages(['auto_renew' => Rules::CONFIRM_AUTO_RENEW]);
        }

        $current = self::fields($domain);
        $updated = $this->update->update($domain->id, DomainInput::fromArray([
            ...Changes::merge($current, Rules::withoutBlank($input, ['expires_on'])),
            'contact_id' => $domain->contactId,
            'category_id' => $domain->categoryId,
        ]));

        return Response::structured([
            'domain' => Present::domain($updated),
            'changes' => Changes::between($current, self::fields($updated)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(DomainData $domain): array
    {
        return [
            'name' => $domain->name,
            'website_id' => $domain->websiteId,
            'registrar' => $domain->registrar,
            'registered_on' => $domain->registeredOn?->toDateString(),
            'expires_on' => $domain->expiresOn->toDateString(),
            'renewal_months' => $domain->renewalMonths,
            'auto_renew' => $domain->autoRenew,
            'renewal_cost' => $domain->renewalCost?->toDecimalString(),
            'account_id' => $domain->accountId,
            'notes' => $domain->notes,
        ];
    }
}
