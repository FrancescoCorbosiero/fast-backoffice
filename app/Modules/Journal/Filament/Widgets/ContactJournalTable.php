<?php

declare(strict_types=1);

namespace App\Modules\Journal\Filament\Widgets;

use App\Modules\Journal\Filament\Resources\JournalEntries\EntryActions;
use App\Modules\Journal\Filament\Resources\JournalEntries\JournalEntryResource;
use App\Modules\Journal\Models\JournalEntry;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class ContactJournalTable extends TableWidget
{
    public int $contactId = 0;

    protected static bool $isDiscovered = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => JournalEntry::query()->where('contact_id', $this->contactId))
            ->heading('Diario')
            ->headerActions([EntryActions::create(['contact_id' => $this->contactId], 'new-journal-entry')])
            ->defaultSort(fn (Builder $query): Builder => JournalEntryResource::newestFirst($query))
            ->columns(JournalEntryResource::entryColumns())
            ->recordActions([EntryActions::edit()])
            ->emptyStateIcon(Heroicon::OutlinedBookOpen)
            ->emptyStateHeading('Nessuna annotazione')
            ->emptyStateDescription('Qui restano lavori, telefonate e decisioni che non creano un documento.')
            ->emptyStateActions([EntryActions::create(['contact_id' => $this->contactId], 'new-journal-entry')])
            ->paginated([10, 25]);
    }
}
