<?php

declare(strict_types=1);

namespace App\Modules\Repositories\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Repositories\Data\RepositoryData;
use App\Modules\Repositories\Data\RepositoryInput;
use App\Modules\Repositories\Enums\RepositoryProvider;
use App\Modules\Repositories\Models\Repository;
use App\Modules\Repositories\Support\GitUrl;
use App\Modules\Websites\Queries\Websites;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Creates or updates a repository: a name, a URL (the provider follows
 * from it unless said otherwise), and the client and site it belongs to.
 */
final readonly class SaveRepository
{
    public function __construct(
        private ConnectionInterface $db,
        private FindContact $contacts,
        private Websites $websites,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function create(RepositoryInput $input): RepositoryData
    {
        $this->validate($input);

        return $this->db->transaction(function () use ($input): RepositoryData {
            $data = Repository::query()->create($this->attributes($input))->toData();
            $this->audit->record('repositories.repository.created', $data->reference(), ['name' => $data->name]);

            return $data;
        });
    }

    /**
     * @throws ValidationException
     */
    public function update(int $repositoryId, RepositoryInput $input): RepositoryData
    {
        $this->validate($input, $repositoryId);
        $repository = Repository::query()->findOrFail($repositoryId);

        return $this->db->transaction(function () use ($repository, $input): RepositoryData {
            $repository->fill($this->attributes($input));
            $changed = array_keys($repository->getDirty());
            $repository->save();
            $data = $repository->toData();

            if ($changed !== []) {
                $this->audit->record('repositories.repository.updated', $data->reference(), ['name' => $data->name, 'changed' => $changed]);
            }

            return $data;
        });
    }

    /**
     * A repository a website's pipeline is built from stays: the database
     * restricts the delete (Pipeline is a layer above, so this is the only
     * way to know) and the owner is told what to do first. Its own
     * transaction, so the refused statement leaves an enclosing one usable.
     *
     * @throws ValidationException
     */
    public function delete(int $repositoryId): void
    {
        try {
            $this->db->transaction(fn () => Repository::query()->whereKey($repositoryId)->delete());
        } catch (QueryException $exception) {
            // PostgreSQL 18 reports a RESTRICT as 23001; earlier versions as 23503.
            if (! in_array($exception->getCode(), ['23001', '23503'], true)) {
                throw $exception;
            }

            throw ValidationException::withMessages(['repository' => 'Scollega prima il repository dalla pipeline del sito.']);
        }
    }

    /**
     * @throws ValidationException
     */
    private function validate(RepositoryInput $input, ?int $ignoreId = null): void
    {
        $errors = [];

        if ($input->name === '') {
            $errors['name'] = 'Dai un nome al repository.';
        }
        if (GitUrl::host($input->url) === null) {
            $errors['url'] = 'Scrivi l\'indirizzo del repository: https://… oppure git@host:… per SSH.';
        } elseif (($same = $this->sameAddress($input->url, $ignoreId)) !== null) {
            $errors['url'] = "Questo repository è già registrato: {$same->name} (id {$same->id}).";
        }
        if ($input->contactId !== null && $this->contacts->byId($input->contactId) === null) {
            $errors['contact_id'] = 'Contatto sconosciuto.';
        }
        if ($input->websiteId !== null && $this->websites->find($input->websiteId) === null) {
            $errors['website_id'] = 'Sito sconosciuto.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The https and the SSH address of one repository are the same repository.
     */
    private function sameAddress(string $url, ?int $ignoreId): ?Repository
    {
        $key = GitUrl::key($url);

        return Repository::query()
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->get()
            ->first(fn (Repository $repository): bool => GitUrl::key($repository->url) === $key);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(RepositoryInput $input): array
    {
        return [
            'name' => $input->name,
            'url' => $input->url,
            'provider' => $input->provider ?? RepositoryProvider::fromUrl($input->url),
            'contact_id' => $input->contactId,
            'website_id' => $input->websiteId,
            'default_branch' => $input->defaultBranch,
            'notes' => $input->notes,
        ];
    }
}
