<?php

declare(strict_types=1);

namespace App\Modules\Journal;

use App\Modules\Contacts\Contracts\ContactPanel;
use App\Modules\Contacts\Events\ContactsMerged;
use App\Modules\Journal\Contributions\JournalContactPanel;
use App\Modules\Journal\Contributions\JournalWebsitePanel;
use App\Modules\Journal\Filament\JournalPlugin;
use App\Modules\Journal\Listeners\RepointMergedContact;
use App\Modules\Websites\Contracts\WebsitePanel;
use App\Support\ModuleServiceProvider;
use Illuminate\Support\Facades\Event;

class JournalServiceProvider extends ModuleServiceProvider
{
    protected function moduleName(): string
    {
        return 'Journal';
    }

    protected function plugin(): ?string
    {
        return JournalPlugin::class;
    }

    public function register(): void
    {
        parent::register();

        $this->app->tag([JournalContactPanel::class], ContactPanel::TAG);
        $this->app->tag([JournalWebsitePanel::class], WebsitePanel::TAG);
    }

    public function boot(): void
    {
        parent::boot();

        Event::listen(ContactsMerged::class, RepointMergedContact::class);
    }
}
