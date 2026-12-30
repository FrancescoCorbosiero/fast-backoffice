<?php

declare(strict_types=1);

namespace App\Modules\Cash\Data;

use App\Kernel\Money\Money;
use App\Modules\Cash\Enums\AccountType;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What it takes to open an account in the books, or to correct one.
 */
final readonly class AccountInput
{
    public function __construct(
        public string $name,
        public AccountType $type,
        public Money $openingBalance,
        public CarbonImmutable $openedOn,
        public ?string $iban = null,
        public bool $isActive = true,
        public ?int $sort = null,
    ) {}

    /**
     * From form state: "opening_balance" as a decimal string, negative when overdrawn.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $iban = Shape::nullableString($data, 'iban');
        $openedOn = Shape::nullableString($data, 'opened_on') ?? throw new InvalidArgumentException('An account has an opening date.');
        $type = $data['type'] ?? null;

        return new self(
            name: trim(Shape::string($data, 'name')),
            type: $type instanceof AccountType ? $type : (AccountType::tryFrom(Shape::string($data, 'type')) ?? throw new InvalidArgumentException('Unknown account type.')),
            openingBalance: Money::fromDecimal(Shape::nullableString($data, 'opening_balance') ?? '0', Shape::nullableString($data, 'currency') ?? 'EUR'),
            openedOn: CarbonImmutable::parse($openedOn)->startOfDay(),
            iban: $iban === null ? null : strtoupper((string) preg_replace('/\s+/', '', $iban)),
            isActive: Shape::bool($data, 'is_active', true),
            sort: isset($data['sort']) ? Shape::int($data, 'sort') : null,
        );
    }
}
