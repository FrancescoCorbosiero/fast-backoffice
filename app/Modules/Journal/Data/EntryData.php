<?php

declare(strict_types=1);

namespace App\Modules\Journal\Data;

use App\Kernel\Reference;
use App\Modules\Journal\Enums\EntryKind;
use Carbon\CarbonImmutable;

final readonly class EntryData
{
    public function __construct(
        public int $id,
        public EntryKind $kind,
        public CarbonImmutable $occurredOn,
        public string $text,
        public ?int $contactId,
        public ?int $websiteId,
    ) {}

    public function reference(): Reference
    {
        return Reference::to('journal_entry', $this->id);
    }
}
