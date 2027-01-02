<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Contacts\Contracts\ContactPanel;
use App\Modules\Contacts\Events\ContactsMerged;
use App\Modules\Leads\Contributions\LeadsContactPanel;
use App\Modules\Leads\Filament\LeadsPlugin;
use App\Modules\Leads\Http\ContactRequestController;
use App\Modules\Leads\Jobs\SendFollowUpReminder;
use App\Modules\Leads\Listeners\RepointMergedContact;
use App\Modules\Scheduling\Contracts\ScheduledJob;
use App\Support\ModuleServiceProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

class LeadsServiceProvider extends ModuleServiceProvider
{
    protected function moduleName(): string
    {
        return 'Leads';
    }

    protected function plugin(): ?string
    {
        return LeadsPlugin::class;
    }

    public function register(): void
    {
        parent::register();

        $this->app->tag([LeadsContactPanel::class], ContactPanel::TAG);
        $this->app->tag([SendFollowUpReminder::class], ScheduledJob::TAG);
    }

    public function boot(): void
    {
        parent::boot();

        Event::listen(ContactsMerged::class, RepointMergedContact::class);

        // No session, no CSRF: the request is authenticated by its signature.
        Route::post('/webhooks/leads', ContactRequestController::class)->middleware('throttle:60,1')->name('webhooks.leads');
    }
}
