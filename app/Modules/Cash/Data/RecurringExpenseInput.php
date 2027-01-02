<?php

declare(strict_types=1);

namespace App\Modules\Cash\Data;

use App\Kernel\Dates\Frequency;
use App\Kernel\Money\Money;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What it takes to put a standing cost on a schedule, or to correct one.
 */
final readonly class RecurringExpenseInput
{
    /**
     * @param  CarbonImmutable  $startedOn  the first occurrence to pay; its day is the day of every one
     */
    public function __construct(
        public string $name,
        public Money $amount,
        public Frequency $frequency,
        public CarbonImmutable $startedOn,
        public ?int $accountId = null,
        public ?int $categoryId = null,
        public ?int $contactId = null,
        public bool $isActive = true,
        public ?string $notes = null,
        public bool $isPersonal = false,
        public bool $autoLog = true,
    ) {}

    /**
     * From form state: "amount" as a decimal string; 0 clears a link.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $startedOn = Shape::nullableString($data, 'started_on') ?? throw new InvalidArgumentException('A recurring expense has a first due date.');
        $frequency = $data['frequency'] ?? null;

        return new self(
            name: trim(Shape::string($data, 'name')),
            amount: Money::fromDecimal(Shape::nullableString($data, 'amount') ?? '0', Shape::nullableString($data, 'currency') ?? 'EUR'),
            frequency: $frequency instanceof Frequency ? $frequency : (Frequency::tryFrom(Shape::string($data, 'frequency')) ?? throw new InvalidArgumentException('Unknown frequency.')),
            startedOn: CarbonImmutable::parse($startedOn)->startOfDay(),
            accountId: Shape::int($data, 'account_id') ?: null,
            categoryId: Shape::int($data, 'category_id') ?: null,
            contactId: Shape::int($data, 'contact_id') ?: null,
            isActive: Shape::bool($data, 'is_active', true),
            notes: Shape::nullableString($data, 'notes'),
            isPersonal: Shape::bool($data, 'is_personal'),
            autoLog: Shape::bool($data, 'auto_log', true),
        );
    }
}
