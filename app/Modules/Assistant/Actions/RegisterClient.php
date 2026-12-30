<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Actions;

use App\Modules\Assistant\Data\ClientRegistration;
use App\Modules\Assistant\Data\RegisteredClient;
use App\Modules\Contacts\Actions\CreateContact;
use App\Modules\Contacts\Data\ContactData;
use App\Modules\Contacts\Data\ContactInput;
use App\Modules\Contacts\Enums\ContactRole;
use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Contacts\Queries\SearchContacts;
use App\Modules\Domains\Actions\CreateDomain;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Domains\Data\DomainInput;
use App\Modules\Repositories\Actions\SaveRepository;
use App\Modules\Repositories\Data\RepositoryData;
use App\Modules\Repositories\Data\RepositoryInput;
use App\Modules\Websites\Actions\CreateWebsite;
use App\Modules\Websites\Data\WebsiteData;
use App\Modules\Websites\Data\WebsiteInput;
use App\Modules\Websites\Queries\Websites;
use App\Support\Shape;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * A client with their website, domain and repository, linked, in one
 * transaction: all of it or nothing.
 */
final readonly class RegisterClient
{
    public function __construct(
        private ConnectionInterface $db,
        private FindContact $contacts,
        private SearchContacts $search,
        private Websites $websites,
        private CreateContact $createContact,
        private CreateWebsite $createWebsite,
        private CreateDomain $createDomain,
        private SaveRepository $saveRepository,
    ) {}

    /**
     * @throws ValidationException
     */
    public function register(ClientRegistration $registration): RegisteredClient
    {
        if (($registration->existingContactId === null) === ($registration->contact === null)) {
            throw ValidationException::withMessages(['contact' => 'Indica un cliente già presente oppure i dati di uno nuovo, non entrambi.']);
        }

        return $this->db->transaction(function () use ($registration): RegisteredClient {
            $contact = $registration->existingContactId === null
                ? $this->newContact($registration->contact ?? [], $registration->allowHomonym)
                : $this->existingContact($registration->existingContactId);
            $website = $registration->website === null ? null : $this->website($registration->website, $contact);
            $domain = $registration->domain === null ? null : $this->domain($registration->domain, $contact, $website);
            $repository = $registration->repository === null ? null : $this->repository($registration->repository, $contact, $website);

            return new RegisteredClient($contact, $registration->existingContactId === null, $website, $domain, $repository);
        });
    }

    private function existingContact(int $id): ContactData
    {
        return $this->contacts->resolve($id)
            ?? throw ValidationException::withMessages(['contact_id' => 'Questo cliente non esiste.']);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function newContact(array $data, bool $allowHomonym): ContactData
    {
        $input = ContactInput::fromArray([...$data, 'roles' => [ContactRole::Client->value]]);

        // ContactInput drops a number it can't read: here nobody would see it go.
        if (Shape::nullableString($data, 'vat_number') !== null && $input->vatNumber === null) {
            throw ValidationException::withMessages(['vat_number' => 'La partita IVA non è leggibile.']);
        }

        if (! $allowHomonym) {
            $this->refuseHomonym($input);
        }

        return $this->createContact->create($input);
    }

    private function refuseHomonym(ContactInput $input): void
    {
        $same = $input->email === null ? null : $this->contacts->byEmail($input->email);
        $name = mb_strtolower($input->displayName());

        foreach ($name === '' || $same !== null ? [] : $this->search->search($input->displayName()) as $candidate) {
            if (mb_strtolower($candidate->displayName) === $name) {
                $same = $candidate;
                break;
            }
        }

        if ($same !== null) {
            throw ValidationException::withMessages(['contact' => "Esiste già {$same->displayName} (id {$same->id}) con lo stesso nome o la stessa email. Usa quel cliente, oppure conferma che è un'altra persona."]);
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function website(array $data, ContactData $contact): WebsiteData
    {
        $input = WebsiteInput::fromArray(['name' => $contact->displayName, ...$data, 'contact_id' => $contact->id]);
        $host = CreateWebsite::host($input->url);
        $existing = $host === null ? null : $this->websites->byHost($host);

        if ($existing !== null) {
            throw ValidationException::withMessages(['website' => "Il sito {$existing->host} è già registrato (id {$existing->id})."]);
        }

        return $this->createWebsite->create($input);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function domain(array $data, ContactData $contact, ?WebsiteData $website): DomainData
    {
        return $this->createDomain->create(DomainInput::fromArray([...$data, 'contact_id' => $contact->id, 'website_id' => $website?->id]));
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function repository(array $data, ContactData $contact, ?WebsiteData $website): RepositoryData
    {
        $name = RepositoryInput::nameFromUrl(Shape::string($data, 'url'));

        return $this->saveRepository->create(RepositoryInput::fromArray(['name' => $name, ...$data, 'contact_id' => $contact->id, 'website_id' => $website?->id]));
    }
}
