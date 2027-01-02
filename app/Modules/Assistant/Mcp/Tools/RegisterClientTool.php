<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Dates\Frequency;
use App\Modules\Assistant\Actions\RegisterClient;
use App\Modules\Assistant\Data\ClientRegistration;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Queries\Accounts;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class RegisterClientTool extends Tool
{
    protected string $name = 'register_client';

    protected string $title = 'Registra un cliente';

    protected string $description = 'Registra in un solo passaggio un cliente con il suo sito, il suo dominio e il suo repository, già collegati tra loro. Per aggiungerli a un cliente già presente, passa contact_id al posto di contact. O va tutto a buon fine, o non viene registrato nulla. Prima di creare proponi anche: email, telefono, dati per la fattura (partita IVA o codice fiscale, indirizzo, codice SdI o PEC), sito con il suo hosting (fornitore, rinnovo, costo), dominio con scadenza e registrar, repository del sito.';

    public function __construct(
        private readonly RegisterClient $register,
        private readonly Accounts $accounts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->integer()->description('Id di un cliente già presente. In alternativa a contact.'),
            'contact' => $schema->object([
                'kind' => $schema->string()->enum(['company', 'individual'])->description('company: azienda, con business_name. individual: persona, con first_name e last_name.')->required(),
                'code' => $schema->string()->description('Codice cliente nel numero delle fatture (2027/001-ABC), da 2 a 5 lettere. Se assente lo assegna il gestionale, dal nome.'),
                'business_name' => $schema->string()->description('Ragione sociale.'),
                'first_name' => $schema->string(),
                'last_name' => $schema->string(),
                'email' => $schema->string(),
                'phone' => $schema->string(),
                'vat_number' => $schema->string()->description('Partita IVA.'),
                'tax_code' => $schema->string()->description('Codice fiscale.'),
                'sdi_code' => $schema->string()->description('Codice destinatario SdI, 7 caratteri.'),
                'pec' => $schema->string(),
                'street' => $schema->string()->description('Via o piazza, senza numero civico.'),
                'street_number' => $schema->string(),
                'postcode' => $schema->string()->description('CAP.'),
                'city' => $schema->string(),
                'province' => $schema->string()->description('Sigla, es. MI.'),
                'country' => $schema->string()->description('Codice a due lettere, IT se assente.'),
                'notes' => $schema->string(),
            ])->description('I dati di un nuovo cliente. Lascia fuori quelli che il titolare non ti dà.'),
            'website' => $schema->object([
                'url' => $schema->string()->description('Indirizzo completo, con https://.')->required(),
                'name' => $schema->string()->description('Se assente, il nome del cliente.'),
                'hosting_provider' => $schema->string(),
                'hosting_renews_on' => $schema->string()->description('Prossimo rinnovo che paga lo studio, YYYY-MM-DD.'),
                'hosting_frequency' => $schema->string()->enum(array_column(Frequency::cases(), 'value'))->description('Ogni quanto lo studio paga il rinnovo.'),
                'hosting_cost' => $schema->string()->description('Quanto costa il rinnovo allo studio, in euro. Non è il prezzo per il cliente. Richiede rinnovo e cadenza.'),
                'hosting_account_id' => $schema->integer()->description('Conto da cui si paga il rinnovo, da list_accounts.'),
                'uptime_enabled' => $schema->boolean()->description('Controlla che il sito sia raggiungibile. Attivo se assente.'),
                'notes' => $schema->string(),
            ]),
            'domain' => $schema->object([
                'name' => $schema->string()->description('Es. esempio.it, senza https://.')->required(),
                'expires_on' => $schema->string()->description('Scadenza, YYYY-MM-DD. Chiedila se non la conosci.')->required(),
                'registrar' => $schema->string(),
                'registered_on' => $schema->string()->description('YYYY-MM-DD.'),
                'auto_renew' => $schema->boolean()->description('Il registrar lo rinnova da solo. Obbligatorio se indichi renewal_cost.'),
                'renewal_cost' => $schema->string()->description('Costo del rinnovo in euro, es. "12.50". Solo se lo paga lo studio.'),
                'account_id' => $schema->integer()->description('Conto da cui si paga il rinnovo, da list_accounts. Con auto_renew e costo, il rinnovo si registra da solo alla scadenza.'),
                'notes' => $schema->string(),
            ]),
            'repository' => $schema->object([
                'url' => $schema->string()->description('Indirizzo https://… o git@host:…, senza token o password.')->required(),
                'name' => $schema->string()->description('Se assente, quello nell\'indirizzo.'),
                'default_branch' => $schema->string()->description('main se assente.'),
                'notes' => $schema->string(),
            ])->description('Il repository del codice, collegato al cliente e al sito registrato qui. Per un sito già presente usa save_repository.'),
            'allow_homonym' => $schema->boolean()->description('Solo se il titolare conferma che il nuovo cliente non è quello omonimo già presente.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'contact_id' => ['nullable', 'integer'],
            'contact' => ['nullable', 'array'],
            'contact.kind' => ['required_with:contact', 'in:company,individual'],
            'contact.*' => ['nullable', 'string', 'max:2000'],
            'website' => ['nullable', 'array'],
            'website.url' => ['required_with:website', 'string', 'max:255'],
            'website.name' => ['nullable', 'string', 'max:200'],
            'website.hosting_provider' => ['nullable', 'string', 'max:200'],
            'website.hosting_renews_on' => ['nullable', Rules::DATE],
            'website.hosting_frequency' => ['nullable', Rule::enum(Frequency::class)],
            'website.hosting_cost' => ['nullable', 'string', Rules::AMOUNT],
            'website.hosting_account_id' => ['nullable', 'integer'],
            'website.uptime_enabled' => ['nullable', 'boolean'],
            'website.notes' => ['nullable', 'string', 'max:2000'],
            'domain' => ['nullable', 'array'],
            'domain.name' => ['required_with:domain', 'string', 'max:253'],
            'domain.expires_on' => ['required_with:domain', Rules::DATE],
            'domain.registrar' => ['nullable', 'string', 'max:200'],
            'domain.registered_on' => ['nullable', Rules::DATE],
            'domain.auto_renew' => ['nullable', 'required_with:domain.renewal_cost', 'boolean'],
            'domain.renewal_cost' => ['nullable', 'string', Rules::AMOUNT],
            'domain.account_id' => ['nullable', 'integer', Rule::in(array_keys($this->accounts->options()))],
            'domain.notes' => ['nullable', 'string', 'max:2000'],
            'repository' => ['nullable', 'array'],
            'repository.url' => ['required_with:repository', 'string', 'max:500'],
            'repository.name' => ['nullable', 'string', 'max:160'],
            'repository.default_branch' => ['nullable', 'string', 'max:120'],
            'repository.notes' => ['nullable', 'string', 'max:2000'],
            'allow_homonym' => ['nullable', 'boolean'],
        ], [...Rules::MESSAGES, 'domain.auto_renew.required_with' => Rules::CONFIRM_AUTO_RENEW, 'domain.account_id.in' => 'Questo conto non esiste.']);

        $registered = $this->register->register(new ClientRegistration(
            existingContactId: isset($input['contact_id']) ? Shape::int($input, 'contact_id') : null,
            contact: self::section($input, 'contact'),
            website: self::section($input, 'website'),
            domain: self::section($input, 'domain'),
            repository: self::section($input, 'repository'),
            allowHomonym: Shape::bool($input, 'allow_homonym'),
        ));

        return Response::structured([
            'contact_created' => $registered->contactCreated,
            'contact' => Present::contact($registered->contact),
            'missing_for_invoicing' => Present::missingForInvoicing($registered->contact),
            'website' => $registered->website === null ? null : Present::website($registered->website),
            'domain' => $registered->domain === null ? null : Present::domain($registered->domain),
            'repository' => $registered->repository === null ? null : Present::repository($registered->repository),
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return ?array<array-key, mixed>
     */
    private static function section(array $input, string $key): ?array
    {
        $section = $input[$key] ?? null;

        return is_array($section) && $section !== [] ? array_filter($section, fn (mixed $value): bool => $value !== null) : null;
    }
}
