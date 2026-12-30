<?php

declare(strict_types=1);

namespace App\Modules\Journal\Data;

use App\Modules\Journal\Enums\EntryKind;
use App\Support\Shape;
use Carbon\CarbonImmutable;

final readonly class EntryInput
{
    public function __construct(
        public ?EntryKind $kind,
        public ?CarbonImmutable $occurredOn,
        public string $text,
        public ?int $contactId = null,
        public ?int $websiteId = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $kind = $data['kind'] ?? null;
        $occurredOn = Shape::nullableString($data, 'occurred_on');

        return new self(
            kind: $kind instanceof EntryKind ? $kind : EntryKind::tryFrom(Shape::string($data, 'kind')),
            occurredOn: $occurredOn === null ? null : CarbonImmutable::parse($occurredOn)->startOfDay(),
            text: trim(Shape::string($data, 'text')),
            contactId: Shape::int($data, 'contact_id') > 0 ? Shape::int($data, 'contact_id') : null,
            websiteId: Shape::int($data, 'website_id') > 0 ? Shape::int($data, 'website_id') : null,
        );
    }
}
