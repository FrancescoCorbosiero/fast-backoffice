<?php

declare(strict_types=1);

namespace App\Modules\Journal\Filament\Resources\JournalEntries;

use App\Modules\Contacts\Data\ContactData;
use App\Modules\Contacts\Filament\Components\ContactLink;
use App\Modules\Contacts\Filament\Components\ContactPicker;
use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Journal\Actions\DeleteEntry;
use App\Modules\Journal\Enums\EntryKind;
use App\Modules\Journal\Filament\Resources\JournalEntries\Pages\ManageJournalEntries;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\Websites\Data\WebsiteData;
use App\Modules\Websites\Filament\Components\WebsiteLink;
use App\Modules\Websites\Queries\Websites;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class JournalEntryResource extends Resource
{
    protected static ?string $model = JournalEntry::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'annotazione';

    protected static ?string $pluralModelLabel = 'Diario';

    protected static ?string $slug = 'journal';

    public static function form(Schema $schema): Schema
    {
        $isMonologue = fn (Get $get): bool => $get('kind') === EntryKind::Monologue->value;

        return $schema->components([
            Select::make('kind')->label('Tipo')->options(EntryKind::options())->required()->selectablePlaceholder(false)->live()
                ->helperText(fn (Get $get): ?string => $isMonologue($get) ? 'Privato: non compare nelle schede né nel report.' : null),
            DatePicker::make('occurred_on')->label('Giorno')->required()->maxDate(fn (): string => today()->toDateString()),
            ContactPicker::make('contact_id', [])->label('Cliente')->live()->hidden($isMonologue),
            Select::make('website_id')->label('Sito')->searchable()->hidden($isMonologue)
                ->options(fn (Get $get): array => self::websiteOptions($get('contact_id'))),
            Textarea::make('text')->label('Testo')->required()->rows(8)->columnSpanFull()
                ->maxLength(fn (Get $get): int => (EntryKind::tryFrom(is_string($get('kind')) ? $get('kind') : '') ?? EntryKind::Work)->maxLength()),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn (Builder $query): Builder => self::newestFirst($query))
            ->columns([
                ...self::entryColumns(),
                TextColumn::make('contact_id')->label('Cliente')->placeholder('—')
                    ->formatStateUsing(fn (int $state, Table $table): string => self::contactNames($table)[$state] ?? '#'.$state)
                    ->url(fn (JournalEntry $record): ?string => $record->contact_id === null ? null : ContactLink::url($record->contact_id)),
                TextColumn::make('website_id')->label('Sito')->placeholder('—')
                    ->formatStateUsing(fn (int $state): string => self::websiteNames()[$state] ?? '#'.$state)
                    ->url(fn (JournalEntry $record): ?string => $record->website_id === null ? null : WebsiteLink::url($record->website_id)),
            ])
            ->filters([
                SelectFilter::make('kind')->label('Tipo')->options(EntryKind::options()),
            ])
            ->recordActions([
                EntryActions::edit(),
                DeleteAction::make()->using(function (JournalEntry $record): bool {
                    app(DeleteEntry::class)->delete($record->id);

                    return true;
                }),
            ])
            ->emptyStateIcon(Heroicon::OutlinedBookOpen)
            ->emptyStateHeading('Il diario è vuoto')
            ->emptyStateDescription('Qui restano lavori, telefonate, decisioni e pensieri che non creano un documento. Di solito li annota Claude.')
            ->paginated([25, 50]);
    }

    /**
     * What every table of entries shows. A monologue's words stay behind "Apri".
     *
     * @return list<TextColumn>
     */
    public static function entryColumns(): array
    {
        return [
            TextColumn::make('occurred_on')->label('Giorno')->date('d/m/Y'),
            TextColumn::make('kind')->label('Tipo')->badge()->color('gray')->formatStateUsing(fn (EntryKind $state): string => $state->label()),
            TextColumn::make('text')->label('Testo')->wrap()->searchable()
                ->state(fn (JournalEntry $record): string => $record->kind === EntryKind::Monologue ? 'Testo privato' : mb_strimwidth($record->text, 0, 300, '…')),
        ];
    }

    /**
     * @param  Builder<JournalEntry>  $query
     * @return Builder<JournalEntry>
     */
    public static function newestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('occurred_on')->orderByDesc('id');
    }

    public static function canDelete(Model $record): bool
    {
        return true;
    }

    public static function getPages(): array
    {
        return ['index' => ManageJournalEntries::route('/')];
    }

    /**
     * The client's sites when one is chosen, suspended ones too; every active site otherwise.
     *
     * @return array<int, string>
     */
    private static function websiteOptions(mixed $contactId): array
    {
        $websites = app(Websites::class);

        return is_numeric($contactId) && (int) $contactId > 0
            ? array_column(array_map(fn (WebsiteData $website): array => ['id' => $website->id, 'label' => $website->name.' · '.$website->host], $websites->forContact((int) $contactId)), 'label', 'id')
            : $websites->options();
    }

    /**
     * The clients on the current page, resolved once.
     *
     * @return array<int, string>
     */
    private static function contactNames(Table $table): array
    {
        $records = $table->getRecords();
        $ids = [];
        foreach ($records instanceof Collection ? $records : $records->items() as $record) {
            if ($record instanceof JournalEntry && $record->contact_id !== null) {
                $ids[] = $record->contact_id;
            }
        }

        return once(fn (): array => array_map(fn (ContactData $contact): string => $contact->displayName, app(FindContact::class)->byIds($ids)));
    }

    /**
     * @return array<int, string>
     */
    private static function websiteNames(): array
    {
        return once(fn (): array => array_map(fn (string $label): string => explode(' · ', $label)[0], app(Websites::class)->options()));
    }
}
