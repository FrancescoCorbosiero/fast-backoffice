<?php

declare(strict_types=1);

namespace App\Modules\Cash\Queries;

use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Models\Movement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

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

    /**
     * Many at once, keyed by id; unknown ids are left out.
     *
     * @param  list<int>  $ids
     * @return array<int, MovementData>
     */
    public function byIds(array $ids): array
    {
        $movements = [];
        foreach (Movement::query()->whereIn('id', $ids)->get() as $movement) {
            $movements[$movement->id] = $movement->toData();
        }

        return $movements;
    }

    /**
     * Money in that counts as revenue and belongs to no document, or only to
     * a document of the given types.
     *
     * @param  list<string>  $orAllocatedTo  reference types
     * @param  list<int>  $except  movement ids
     * @return list<MovementData> oldest first
     */
    public function revenueWithoutDocument(array $orAllocatedTo = [], array $except = [], ?int $contactId = null): array
    {
        return array_values(Movement::query()
            ->where('direction', Direction::In->value)
            ->where('is_taxable', true)
            ->where(function (Builder $query) use ($orAllocatedTo): void {
                $query->whereNull('allocation');
                foreach ($orAllocatedTo as $type) {
                    $query->orWhereRaw("split_part(allocation, ':', 1) = ?", [$type]);
                }
            })
            ->whereNotIn('id', $except)
            ->when($contactId !== null, fn (Builder $query): Builder => $query->where('contact_id', $contactId))
            ->orderBy('occurred_on')->orderBy('id')->get()
            ->map(fn (Movement $movement): MovementData => $movement->toData())->all());
    }
}
