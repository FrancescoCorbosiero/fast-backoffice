<?php

declare(strict_types=1);

namespace App\Modules\Cash\Queries;

use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Models\Movement;
use Carbon\CarbonImmutable;

final readonly class Movements
{
    public function find(int $id): ?MovementData
    {
        return Movement::query()->find($id)?->toData();
    }

    /**
     * @return list<MovementData> newest first
     */
    public function forContact(int $contactId, int $limit = 100): array
    {
        return array_values(Movement::query()->where('contact_id', $contactId)->orderByDesc('occurred_on')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (Movement $movement): MovementData => $movement->toData())->all());
    }

    /**
     * @return list<MovementData> newest first
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to, Direction $direction, int $limit = 100): array
    {
        return array_values(Movement::query()->between($from, $to)->where('direction', $direction->value)
            ->orderByDesc('occurred_on')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (Movement $movement): MovementData => $movement->toData())->all());
    }
}
