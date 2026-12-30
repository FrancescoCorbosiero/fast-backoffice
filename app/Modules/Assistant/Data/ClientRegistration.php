<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Data;

/**
 * A client to register in one step: a new contact or one already here, and
 * optionally a website, a domain and a repository. The arrays have the keys the modules'
 * own inputs read (ContactInput, WebsiteInput, DomainInput, RepositoryInput).
 */
final readonly class ClientRegistration
{
    /**
     * @param  ?array<array-key, mixed>  $contact
     * @param  ?array<array-key, mixed>  $website
     * @param  ?array<array-key, mixed>  $domain
     * @param  ?array<array-key, mixed>  $repository
     * @param  bool  $allowHomonym  a contact with the same name or email exists, and this is someone else
     */
    public function __construct(
        public ?int $existingContactId = null,
        public ?array $contact = null,
        public ?array $website = null,
        public ?array $domain = null,
        public ?array $repository = null,
        public bool $allowHomonym = false,
    ) {}
}
