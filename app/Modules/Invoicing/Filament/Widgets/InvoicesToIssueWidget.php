<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Filament\Widgets;

use App\Modules\Invoicing\Data\PendingInvoice;
use App\Modules\Invoicing\Filament\Pages\InvoicesToIssuePage;
use App\Modules\Invoicing\Queries\PendingInvoices;
use Carbon\CarbonImmutable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * The reminder at the top of the dashboard: the invoices closest to their
 * deadline, one by one. Gone once there are none.
 */
class InvoicesToIssueWidget extends StatsOverviewWidget
{
    private const int SHOWN = 3;

    protected static ?int $sort = -2;

    protected ?string $heading = 'Fatture da emettere';

    public static function canView(): bool
    {
        return app(PendingInvoices::class)->all() !== [];
    }

    protected function getDescription(): ?string
    {
        $count = count(app(PendingInvoices::class)->all());

        return $count > self::SHOWN ? "Le più urgenti di {$count}." : null;
    }

    protected function getStats(): array
    {
        $today = CarbonImmutable::today();

        return array_map(
            fn (PendingInvoice $pending): Stat => Stat::make($pending->customerName ?? $pending->description, $pending->amount->format())
                ->description(($pending->isIssued() ? 'da inviare' : 'da emettere').' entro il '.$pending->deadline()->isoFormat('D MMMM').': '.$pending->countdown($today))
                ->color($pending->color($today))
                ->url(InvoicesToIssuePage::getUrl()),
            array_slice(app(PendingInvoices::class)->all(), 0, self::SHOWN),
        );
    }
}
