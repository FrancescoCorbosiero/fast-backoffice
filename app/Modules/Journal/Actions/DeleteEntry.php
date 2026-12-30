<?php

declare(strict_types=1);

namespace App\Modules\Journal\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Journal\Models\JournalEntry;
use Illuminate\Database\ConnectionInterface;

final readonly class DeleteEntry
{
    public function __construct(private ConnectionInterface $db, private RecordAuditEntry $audit) {}

    public function delete(int $entryId): void
    {
        $this->db->transaction(function () use ($entryId): void {
            $entry = JournalEntry::query()->lockForUpdate()->findOrFail($entryId);
            $entry->delete();
            $this->audit->record('journal.entry.deleted', $entry->toData()->reference(), ['kind' => $entry->kind->value, 'occurred_on' => $entry->occurred_on->toDateString()]);
        });
    }
}
