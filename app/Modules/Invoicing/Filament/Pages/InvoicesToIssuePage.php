<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Filament\Pages;

use App\Modules\Invoicing\Actions\MarkIncomeInvoiced;
use App\Modules\Invoicing\Actions\ReopenIncomeInvoicing;
use App\Modules\Invoicing\Data\IncomeInvoicingInput;
use App\Modules\Invoicing\Data\PendingInvoice;
use App\Modules\Invoicing\Enums\IncomeOutcome;
use App\Modules\Invoicing\Filament\Resources\Invoices\InvoiceResource;
use App\Modules\Invoicing\Filament\Resources\PaymentRequests\PaymentRequestResource;
use App\Modules\Invoicing\Queries\PendingInvoices;
use App\Modules\Invoicing\Queries\SuggestedNumbers;
use App\Support\Filament\FormErrors;
use App\Support\Shape;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * What still has to be invoiced, with the days left: income recorded in cash
 * with no invoice, and invoices issued here but not sent. The owner issues on
 * the Agenzia's portal and marks the number here. "Già chiuse" shows what was
 * marked, to check it or take it back.
 */
class InvoicesToIssuePage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static string|UnitEnum|null $navigationGroup = 'Fatturazione';

    protected static ?string $navigationLabel = 'Fatture da emettere';

    protected static ?string $title = 'Fatture da emettere';

    protected static ?string $slug = 'invoices-to-issue';

    protected static ?int $navigationSort = 1;

    #[Url]
    public bool $settled = false;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->settled
            ? 'Le ultime entrate segnate come fatturate sul portale o da non fatturare.'
            : 'Ogni compenso va fatturato entro 12 giorni dall\'incasso, anche se l\'ultimo cade di sabato o in un festivo.';
    }

    public static function getNavigationBadge(): ?string
    {
        $count = count(app(PendingInvoices::class)->all());

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        $first = app(PendingInvoices::class)->all()[0] ?? null;

        return $first?->color(CarbonImmutable::today());
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Fatture da emettere o da inviare';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('switch')
                ->label($this->settled ? 'Da emettere' : 'Già chiuse')
                ->icon($this->settled ? Heroicon::OutlinedBellAlert : Heroicon::OutlinedCheckCircle)
                ->color('gray')
                ->url(static::getUrl($this->settled ? [] : ['settled' => 1])),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->settled ? self::settledRows() : self::pendingRows())
            ->columns([
                TextColumn::make('operation_on')->label('Incassata il')->date('d/m/Y')->description(fn (array $record): ?string => Shape::nullableString($record, 'operation_note')),
                TextColumn::make('customer')->label('Cliente')->placeholder('senza cliente'),
                TextColumn::make('description')->label('Descrizione')->wrap(),
                TextColumn::make('amount')->label('Importo')->alignEnd(),
                TextColumn::make('suggested_number')->label('Numero proposto')->placeholder('—')->copyable()->visible(! $this->settled),
                TextColumn::make('state')->label($this->settled ? 'Fattura' : 'Entro il')->badge()
                    ->color(fn (array $record): string => Shape::string($record, 'color'))
                    ->description(fn (array $record): ?string => Shape::nullableString($record, 'detail')),
            ])
            ->recordActions([
                Action::make('issued')
                    ->label('Emessa sul portale')
                    ->icon(Heroicon::OutlinedDocumentCheck)
                    ->visible(fn (array $record): bool => isset($record['movement_id']) && ! $this->settled)
                    ->modalDescription('Segna la fattura che hai già emesso sul portale dell\'Agenzia. Da qui non parte nulla.')
                    ->fillForm(fn (array $record): array => ['number' => Shape::nullableString($record, 'suggested_number'), 'issued_on' => Shape::string($record, 'operation_on')])
                    ->schema([
                        TextInput::make('number')->label('Numero')->helperText('Proposto dall\'ultimo numero registrato qui: correggilo se sul portale è diverso.')->required()->maxLength(20),
                        DatePicker::make('issued_on')->label('Data della fattura')->required()->maxDate(today()),
                        Toggle::make('shares_number')->label('La stessa fattura copre anche un\'altra entrata già segnata'),
                    ])
                    ->action(fn (array $record, array $data, Schema $schema) => $this->mark($record, $schema, IncomeInvoicingInput::issued(
                        Shape::string($data, 'number'),
                        CarbonImmutable::parse(Shape::string($data, 'issued_on')),
                        Shape::bool($data, 'shares_number'),
                    ))),
                Action::make('notDue')
                    ->label('Non dovuta')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('gray')
                    ->visible(fn (array $record): bool => isset($record['movement_id']) && ! $this->settled)
                    ->modalDescription('Per un compenso la fattura è sempre dovuta. Se è denaro tuo, un prestito o un rimborso, correggi l\'entrata togliendola dai ricavi.')
                    ->schema([TextInput::make('reason')->label('Motivo')->required()->maxLength(200)])
                    ->action(fn (array $record, array $data, Schema $schema) => $this->mark($record, $schema, IncomeInvoicingInput::notDue(Shape::string($data, 'reason')))),
                Action::make('reopen')
                    ->label('Riapri')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->visible(fn (): bool => $this->settled)
                    ->requiresConfirmation()
                    ->modalDescription('L\'entrata torna tra quelle da fatturare.')
                    ->action(function (array $record): void {
                        app(ReopenIncomeInvoicing::class)->reopen(Shape::int($record, 'movement_id'));
                        $this->flushCachedTableRecords();
                        Notification::make()->title('Entrata da fatturare')->success()->send();
                    }),
                Action::make('open')
                    ->label('Apri')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->color('gray')
                    ->visible(fn (array $record): bool => isset($record['url']))
                    ->url(fn (array $record): ?string => Shape::nullableString($record, 'url')),
            ])
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle)
            ->emptyStateHeading($this->settled ? 'Nessuna entrata segnata' : 'Nessuna fattura da emettere')
            ->emptyStateDescription($this->settled ? null : 'Le entrate registrate in cassa senza fattura compaiono qui da sole.')
            ->paginated(false);
    }

    /**
     * @param  array<array-key, mixed>  $record
     */
    private function mark(array $record, Schema $schema, IncomeInvoicingInput $input): void
    {
        try {
            app(MarkIncomeInvoiced::class)->mark([Shape::int($record, 'movement_id')], $input);
        } catch (ValidationException $exception) {
            FormErrors::onSchema($schema, $exception);
        }

        $this->flushCachedTableRecords();
        Notification::make()->title($input->outcome === IncomeOutcome::Issued ? "Fattura {$input->number} segnata" : 'Entrata segnata come da non fatturare')->success()->send();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function pendingRows(): array
    {
        $today = CarbonImmutable::today();
        $rows = [];
        $all = app(PendingInvoices::class)->all();
        $numbers = app(SuggestedNumbers::class)->for($all, $today);

        foreach ($all as $pending) {
            $rows[$pending->reference->type.'-'.$pending->reference->key] = [
                'movement_id' => $pending->isIssued() ? null : (int) $pending->reference->key,
                'operation_on' => $pending->operationOn->toDateString(),
                'operation_note' => $pending->isIssued() ? 'data della fattura' : null,
                'customer' => $pending->customerName,
                'description' => $pending->isIssued() ? $pending->description.', emessa e da inviare a SdI' : $pending->description,
                'amount' => $pending->amount->format(),
                'suggested_number' => $numbers[$pending->reference->toString()] ?? null,
                'state' => $pending->deadline()->isoFormat('D MMM YYYY'),
                'detail' => $pending->countdown($today),
                'color' => $pending->color($today),
                'url' => self::documentUrl($pending),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function settledRows(): array
    {
        $rows = [];

        foreach (app(PendingInvoices::class)->settled() as ['income' => $income, 'outcome' => $outcome, 'customerName' => $customer]) {
            $rows['cash_movement-'.$income->id] = [
                'movement_id' => $income->id,
                'operation_on' => $income->occurredOn->toDateString(),
                'customer' => $customer,
                'description' => $income->description,
                'amount' => $income->amount->format(),
                'state' => $outcome->number ?? $outcome->outcome->label(),
                'detail' => $outcome->issuedOn === null ? $outcome->reason : 'del '.$outcome->issuedOn->isoFormat('D MMM YYYY'),
                'color' => $outcome->outcome->color(),
            ];
        }

        return $rows;
    }

    /**
     * Where the app can finish the job: the issued document, or the paid
     * request that becomes an invoice.
     */
    private static function documentUrl(PendingInvoice $pending): ?string
    {
        return match (true) {
            $pending->isIssued() => InvoiceResource::getUrl('view', ['record' => $pending->reference->key]),
            $pending->paymentRequest !== null => PaymentRequestResource::getUrl('view', ['record' => $pending->paymentRequest->key]),
            default => null,
        };
    }
}
