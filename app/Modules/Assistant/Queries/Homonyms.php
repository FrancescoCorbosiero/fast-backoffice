<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Queries;

use App\Modules\Contacts\Data\ContactData;
use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Contacts\Queries\SearchContacts;

/**
 * The contact that a new one would double: same email, or same name.
 */
final readonly class Homonyms
{
    public function __construct(
        private FindContact $contacts,
        private SearchContacts $search,
    ) {}

    public function find(string $displayName, ?string $email): ?ContactData
    {
        $same = $email === null ? null : $this->contacts->byEmail($email);
        $name = mb_strtolower($displayName);

        foreach ($name === '' || $same !== null ? [] : $this->search->search($displayName) as $candidate) {
            if (mb_strtolower($candidate->displayName) === $name) {
                return $candidate;
            }
        }

        return $same;
    }
}
