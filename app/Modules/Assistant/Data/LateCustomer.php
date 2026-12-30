<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Data;

use App\Kernel\Money\Money;

final readonly class LateCustomer
{
    /**
     * @param  non-empty-list<LateDocument>  $documents  the oldest due date first
     */
    public function __construct(
        public int $contactId,
        public string $name,
        public ?string $email,
        public ?string $phone,
        public Money $outstanding,
        public array $documents,
    ) {}
}
