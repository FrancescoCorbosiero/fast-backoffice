<?php

declare(strict_types=1);

namespace App\Modules\Journal\Queries;

use App\Modules\Journal\Data\EntryData;
use App\Modules\Journal\Enums\EntryKind;
use App\Modules\Journal\Models\JournalEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The journal. Monologues are private: only find() and a search for that
 * kind return them.
 */
final readonly class Journal
{
    public function find(int $id): ?EntryData
    {
        return JournalEntry::query()->find($id)?->toData();
    }

    /**
     * @param  ?EntryKind  $kind  null for every kind but monologues
     * @return list<EntryData> newest first
     */
    public function search(
        ?EntryKind $kind = null,
        ?CarbonImmutable $from = null,
        ?CarbonImmutable $to = null,
        ?int $contactId = null,
        ?int $websiteId = null,
        ?string $term = null,
        int $limit = 50,
    ): array {
        return $this->map(JournalEntry::query()
            ->when($kind !== null, fn (Builder $query): Builder => $query->where('kind', $kind), fn (Builder $query): Builder => $query->where('kind', '!=', EntryKind::Monologue))
            ->when($from !== null, fn (Builder $query): Builder => $query->where('occurred_on', '>=', $from?->toDateString()))
            ->when($to !== null, fn (Builder $query): Builder => $query->where('occurred_on', '<=', $to?->toDateString()))
            ->when($contactId !== null, fn (Builder $query): Builder => $query->where('contact_id', $contactId))
            ->when($websiteId !== null, fn (Builder $query): Builder => $query->where('website_id', $websiteId))
            ->when($term !== null, fn (Builder $query): Builder => $query->whereLike('text', '%'.addcslashes((string) $term, '\\%_').'%'))
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->all());
    }

    /**
     * @return list<EntryData> newest first
     */
    public function forContact(int $contactId, int $limit = 50): array
    {
        return $this->search(contactId: $contactId, limit: $limit);
    }

    /**
     * What was done and decided in a period, both days included: no to-dos, no monologues.
     *
     * @return list<EntryData> oldest first
     */
    public function doneBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->map(JournalEntry::query()
            ->whereIn('kind', EntryKind::done())
            ->whereBetween('occurred_on', [$from->toDateString(), $to->toDateString()])
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get()
            ->all());
    }

    /**
     * @param  array<int, JournalEntry>  $entries
     * @return list<EntryData>
     */
    private function map(array $entries): array
    {
        return array_values(array_map(fn (JournalEntry $entry): EntryData => $entry->toData(), $entries));
    }
}
