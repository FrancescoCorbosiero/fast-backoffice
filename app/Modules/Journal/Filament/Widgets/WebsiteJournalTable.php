<?php

declare(strict_types=1);

namespace App\Modules\Journal\Filament\Widgets;

use App\Modules\Journal\Contributions\JournalWebsitePanel;
use App\Modules\Journal\Filament\Resources\JournalEntries\EntryActions;
use App\Modules\Journal\Filament\Resources\JournalEntries\JournalEntryResource;
use App\Modules\Journal\Models\JournalEntry;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class WebsiteJournalTable extends TableWidget
{
    public int $websiteId = 0;

    protected static bool $isDiscovered = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => JournalEntry::query()->where('website_id', $this->websiteId))
            ->heading('Diario')
            ->headerActions([JournalWebsitePanel::newEntry($this->websiteId)])
            ->defaultSort(fn (Builder $query): Builder => JournalEntryResource::newestFirst($query))
            ->columns(JournalEntryResource::entryColumns())
            ->recordActions([EntryActions::edit()])
            ->emptyStateIcon(Heroicon::OutlinedBookOpen)
            ->emptyStateHeading('Nessuna annotazione')
            ->emptyStateDescription('Qui restano i lavori e le decisioni su questo sito.')
            ->emptyStateActions([JournalWebsitePanel::newEntry($this->websiteId)])
            ->paginated([10, 25]);
    }
}
