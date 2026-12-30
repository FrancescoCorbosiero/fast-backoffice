<?php

declare(strict_types=1);

namespace App\Modules\Audit\Queries;

use App\Kernel\Reference;
use App\Modules\Audit\Data\AuditEntryData;
use App\Modules\Audit\Enums\AuditChannel;
use App\Modules\Audit\Models\AuditEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final readonly class AuditTrail
{
    /**
     * @return list<AuditEntryData>
     */
    public function latest(int $limit = 50): array
    {
        return array_values(AuditEntry::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (AuditEntry $entry): AuditEntryData => $entry->toData())
            ->all());
    }

    /**
     * What was recorded in a period, both days included.
     *
     * @param  ?list<Reference>  $subjects  only about these records; null for all
     * @return list<AuditEntryData> newest first
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to, ?array $subjects = null, ?AuditChannel $channel = null, int $limit = 200): array
    {
        return array_values(AuditEntry::query()
            ->whereBetween('created_at', [$from->startOfDay(), $to->endOfDay()])
            ->when($subjects !== null, fn (Builder $query): Builder => $query->whereIn('subject', array_map(fn (Reference $subject): string => $subject->toString(), $subjects ?? [])))
            ->when($channel !== null, fn (Builder $query): Builder => $query->where('channel', $channel))
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (AuditEntry $entry): AuditEntryData => $entry->toData())
            ->all());
    }

    /**
     * Everything recorded about one record, oldest first.
     *
     * @return list<AuditEntryData>
     */
    public function forSubject(Reference $subject): array
    {
        return array_values(AuditEntry::query()
            ->where('subject', $subject->toString())
            ->orderBy('id')
            ->get()
            ->map(fn (AuditEntry $entry): AuditEntryData => $entry->toData())
            ->all());
    }
}
