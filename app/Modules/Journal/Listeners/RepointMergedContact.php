<?php

declare(strict_types=1);

namespace App\Modules\Journal\Listeners;

use App\Modules\Contacts\Events\ContactsMerged;
use App\Modules\Journal\Models\JournalEntry;

final class RepointMergedContact
{
    public function handle(ContactsMerged $event): void
    {
        JournalEntry::query()->where('contact_id', $event->mergedContactId)->update(['contact_id' => $event->contactId]);
    }
}
