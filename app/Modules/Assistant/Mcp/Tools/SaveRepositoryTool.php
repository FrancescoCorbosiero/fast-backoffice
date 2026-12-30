<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Changes;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Repositories\Actions\SaveRepository;
use App\Modules\Repositories\Data\RepositoryData;
use App\Modules\Repositories\Data\RepositoryInput;
use App\Modules\Repositories\Queries\Repositories;
use App\Modules\Websites\Queries\Websites;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * A record in Repositories and nothing else: it neither needs nor starts the
 * delivery pipeline, which has its own link (docs/pipeline.md).
 */
#[IsDestructive(false)]
class SaveRepositoryTool extends Tool
{
    protected string $name = 'save_repository';

    protected string $title = 'Collega o corregge un repository';

    protected string $description = 'Registra il repository del codice di un sito o di un cliente, oppure ne corregge uno se passi repository_id: cambiano solo i campi indicati, una stringa vuota svuota le note. Salva solo il collegamento: non legge e non cambia il codice. Prima di creare proponi anche: sito, cliente, branch principale se non è main.';

    private const array BLANK = ['name' => null, 'url' => null, 'contact_id' => null, 'website_id' => null, 'default_branch' => 'main', 'notes' => null];

    public function __construct(
        private readonly SaveRepository $save,
        private readonly Repositories $repositories,
        private readonly Websites $websites,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'repository_id' => $schema->integer()->description('Solo per correggere un repository esistente, da contact_overview.'),
            'url' => $schema->string()->description('Indirizzo https://… o git@host:…, senza token o password. Obbligatorio per un nuovo repository.'),
            'name' => $schema->string()->description('Se assente, quello nell\'indirizzo.'),
            'website_id' => $schema->integer()->description('Sito, da contact_overview: porta con sé il suo cliente. 0 per scollegarlo.'),
            'contact_id' => $schema->integer()->description('Cliente, da search_contacts. Serve solo senza sito, o per passare al sito di un altro cliente. 0 per toglierlo.'),
            'default_branch' => $schema->string()->description('main se assente.'),
            'notes' => $schema->string()->description('Sostituisce le note presenti.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'repository_id' => ['nullable', 'integer'],
            'url' => ['required_without:repository_id', 'nullable', 'string', 'max:500'],
            'name' => ['nullable', 'string', 'max:160'],
            'website_id' => ['nullable', 'integer'],
            'contact_id' => ['nullable', 'integer'],
            'default_branch' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], Rules::MESSAGES);

        $existing = isset($input['repository_id'])
            ? ($this->repositories->find(Shape::int($input, 'repository_id')) ?? throw ValidationException::withMessages(['repository_id' => 'Questo repository non esiste.']))
            : null;
        $current = $existing === null ? self::BLANK : self::fields($existing);
        $new = Changes::merge($current, Rules::withoutBlank($input, ['url', 'name', 'default_branch']));
        $new['name'] ??= RepositoryInput::nameFromUrl(Shape::string($new, 'url'));
        $new['contact_id'] = $this->contactOf($new);

        // A provider chosen by hand in the panel stays as long as the address does.
        if ($existing !== null && $new['url'] === $existing->url) {
            $new['provider'] = $existing->provider->value;
        }

        $repository = RepositoryInput::fromArray($new);
        $saved = $existing === null ? $this->save->create($repository) : $this->save->update($existing->id, $repository);

        return Response::structured([
            'created' => $existing === null,
            'repository' => Present::repository($saved),
            'changes' => $existing === null ? [] : Changes::between($current, self::fields($saved)),
        ]);
    }

    /**
     * A repository's site and client never disagree: the site brings its own.
     *
     * @param  array<array-key, mixed>  $new
     *
     * @throws ValidationException
     */
    private function contactOf(array $new): int
    {
        $contactId = Shape::int($new, 'contact_id', 0);
        $websiteId = Shape::int($new, 'website_id', 0);

        if ($websiteId <= 0) {
            return $contactId;
        }

        $website = $this->websites->find($websiteId)
            ?? throw ValidationException::withMessages(['website_id' => 'Questo sito non esiste.']);

        if ($contactId > 0 && $contactId !== $website->contactId) {
            throw ValidationException::withMessages(['website_id' => 'Il sito e il cliente non corrispondono: questo sito è di un altro cliente.']);
        }

        return $website->contactId;
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(RepositoryData $repository): array
    {
        return [
            'name' => $repository->name,
            'url' => $repository->url,
            'contact_id' => $repository->contactId,
            'website_id' => $repository->websiteId,
            'default_branch' => $repository->defaultBranch,
            'notes' => $repository->notes,
        ];
    }
}
