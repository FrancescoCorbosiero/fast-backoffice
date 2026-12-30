<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Data;

use App\Kernel\Dates\Frequency;
use App\Kernel\Money\Money;
use App\Kernel\Money\VatRate;
use App\Kernel\Vat\Natura;
use App\Support\Shape;

/**
 * What it takes to put a service in the listino, or to correct one.
 */
final readonly class ServiceInput
{
    public function __construct(
        public string $name,
        public Money $unitPrice,
        public VatRate $vatRate,
        public ?string $description = null,
        public ?Natura $natura = null,
        public ?Frequency $cadence = null,
        public bool $isActive = true,
    ) {}

    /**
     * From form state: "unit_price" and "vat_percent" as people write them.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rate = VatRate::fromPercentString(Shape::nullableString($data, 'vat_percent') ?? '0');
        $natura = $data['natura'] ?? null;
        $cadence = $data['cadence'] ?? null;

        return new self(
            name: trim(Shape::string($data, 'name')),
            unitPrice: Money::fromDecimal(Shape::nullableString($data, 'unit_price') ?? '0'),
            vatRate: $rate,
            description: Shape::nullableString($data, 'description'),
            natura: match (true) {
                ! $rate->isZero() => null,
                $natura instanceof Natura => $natura,
                default => Natura::tryFrom(Shape::string($data, 'natura')),
            },
            cadence: $cadence instanceof Frequency ? $cadence : Frequency::tryFrom(Shape::string($data, 'cadence')),
            isActive: Shape::bool($data, 'is_active', true),
        );
    }
}
