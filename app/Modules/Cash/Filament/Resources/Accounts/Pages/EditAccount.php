<?php

declare(strict_types=1);

namespace App\Modules\Cash\Filament\Resources\Accounts\Pages;

use App\Modules\Cash\Actions\SaveAccount;
use App\Modules\Cash\Data\AccountInput;
use App\Modules\Cash\Filament\Components\Amounts;
use App\Modules\Cash\Filament\Resources\Accounts\AccountResource;
use App\Modules\Cash\Models\Account;
use App\Support\Filament\FormErrors;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LogicException;

class EditAccount extends EditRecord
{
    protected static string $resource = AccountResource::class;

    protected function getHeaderActions(): array
    {
        return [AccountResource::statementAction()];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['opening_balance'] = Amounts::decimal($data['opening_balance_cents'] ?? 0);

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $record instanceof Account) {
            throw new LogicException('The page edits accounts.');
        }

        try {
            app(SaveAccount::class)->save(AccountInput::fromArray($data), $record->id);
        } catch (ValidationException $exception) {
            FormErrors::onSchema($this->form, $exception);
        }

        return $record->refresh();
    }

    protected function getRedirectUrl(): string
    {
        return AccountResource::getUrl('index');
    }
}
