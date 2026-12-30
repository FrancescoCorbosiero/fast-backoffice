<?php

declare(strict_types=1);

namespace App\Modules\Journal\Filament\Resources\JournalEntries;

use App\Modules\Journal\Actions\SaveEntry;
use App\Modules\Journal\Data\EntryInput;
use App\Modules\Journal\Models\JournalEntry;
use App\Support\Filament\FormErrors;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

/**
 * The modals that write and correct an entry, on the journal's page and on
 * a contact's or a website's.
 */
final class EntryActions
{
    /**
     * @param  array<string, int|null>  $prefill  the contact and the website, where they are known
     */
    public static function create(array $prefill = [], string $name = 'create'): Action
    {
        return Action::make($name)
            ->label('Nuova annotazione')
            ->icon(Heroicon::OutlinedBookOpen)
            ->modalHeading('Nuova annotazione')
            ->modalSubmitActionLabel('Annota')
            ->schema(fn (Schema $schema): Schema => JournalEntryResource::form($schema))
            ->fillForm(['kind' => 'work', 'occurred_on' => Date::today()->toDateString(), ...array_filter($prefill, fn (?int $value): bool => $value !== null && $value > 0)])
            ->action(function (array $data, Schema $schema): void {
                self::save($data, $schema);
                Notification::make()->title('Annotazione salvata')->success()->send();
            });
    }

    public static function edit(): Action
    {
        return Action::make('edit')
            ->label('Apri')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalHeading('Annotazione')
            ->modalSubmitActionLabel('Salva')
            ->schema(fn (Schema $schema): Schema => JournalEntryResource::form($schema))
            ->fillForm(fn (JournalEntry $record): array => [
                'kind' => $record->kind->value,
                'occurred_on' => $record->occurred_on->toDateString(),
                'text' => $record->text,
                'contact_id' => $record->contact_id,
                'website_id' => $record->website_id,
            ])
            ->action(function (JournalEntry $record, array $data, Schema $schema): void {
                self::save($data, $schema, $record->id);
                Notification::make()->title('Annotazione aggiornata')->success()->send();
            });
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function save(array $data, Schema $schema, ?int $entryId = null): void
    {
        try {
            app(SaveEntry::class)->save(EntryInput::fromArray($data), $entryId);
        } catch (ValidationException $exception) {
            FormErrors::onSchema($schema, $exception);
        }
    }
}
