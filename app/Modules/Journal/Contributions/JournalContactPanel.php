<?php

declare(strict_types=1);

namespace App\Modules\Journal\Contributions;

use App\Modules\Contacts\Contracts\ContactPanel;
use App\Modules\Journal\Filament\Resources\JournalEntries\EntryActions;
use App\Modules\Journal\Filament\Widgets\ContactJournalTable;
use Filament\Actions\Action;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Livewire;

final class JournalContactPanel implements ContactPanel
{
    public function key(): string
    {
        return 'journal';
    }

    public function label(): string
    {
        return 'Diario';
    }

    public function sort(): int
    {
        return 48;
    }

    public function component(int $contactId): Component
    {
        return Livewire::make(ContactJournalTable::class, ['contactId' => $contactId]);
    }

    public function createAction(int $contactId): Action
    {
        return EntryActions::create(['contact_id' => $contactId], 'new-journal-entry');
    }
}
