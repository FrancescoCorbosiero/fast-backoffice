<?php

declare(strict_types=1);

namespace App\Modules\Journal\Filament;

use App\Modules\Journal\Filament\Resources\JournalEntries\JournalEntryResource;
use Filament\Contracts\Plugin;
use Filament\Panel;

class JournalPlugin implements Plugin
{
    public function getId(): string
    {
        return 'journal';
    }

    public function register(Panel $panel): void
    {
        $panel->resources([JournalEntryResource::class]);
    }

    public function boot(Panel $panel): void {}
}
