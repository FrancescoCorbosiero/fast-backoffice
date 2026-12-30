<?php

declare(strict_types=1);

namespace App\Modules\Journal\Filament\Resources\JournalEntries\Pages;

use App\Modules\Journal\Filament\Resources\JournalEntries\EntryActions;
use App\Modules\Journal\Filament\Resources\JournalEntries\JournalEntryResource;
use Filament\Resources\Pages\ManageRecords;

class ManageJournalEntries extends ManageRecords
{
    protected static string $resource = JournalEntryResource::class;

    protected function getHeaderActions(): array
    {
        return [EntryActions::create()];
    }
}
