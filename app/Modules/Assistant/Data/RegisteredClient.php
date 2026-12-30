<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Data;

use App\Modules\Contacts\Data\ContactData;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Repositories\Data\RepositoryData;
use App\Modules\Websites\Data\WebsiteData;

final readonly class RegisteredClient
{
    public function __construct(
        public ContactData $contact,
        public bool $contactCreated,
        public ?WebsiteData $website,
        public ?DomainData $domain,
        public ?RepositoryData $repository,
    ) {}
}
