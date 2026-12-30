<?php

declare(strict_types=1);

namespace App\Modules\Journal\Contributions;

use App\Modules\Journal\Filament\Resources\JournalEntries\EntryActions;
use App\Modules\Journal\Filament\Widgets\WebsiteJournalTable;
use App\Modules\Websites\Contracts\WebsitePanel;
use App\Modules\Websites\Queries\Websites;
use Filament\Actions\Action;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Livewire;

final class JournalWebsitePanel implements WebsitePanel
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
        return 40;
    }

    public function component(int $websiteId): Component
    {
        return Livewire::make(WebsiteJournalTable::class, ['websiteId' => $websiteId]);
    }

    public function createAction(int $websiteId): Action
    {
        return self::newEntry($websiteId);
    }

    public static function newEntry(int $websiteId): Action
    {
        return EntryActions::create(['contact_id' => app(Websites::class)->find($websiteId)?->contactId, 'website_id' => $websiteId], 'new-journal-entry');
    }
}
